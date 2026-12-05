<?php
// src/Controllers/DeployController.php
declare(strict_types=1);

namespace ModerationHub\Controllers;

use ModerationHub\Services\MigrationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

/**
 * GitHub auto-deploy webhook.
 *
 * Listens at POST /webhook/github. When the configured branch receives a push,
 * pulls the new commits with a fast-forward-only `git pull` in the project root,
 * installs the PHP dependencies when `composer.lock` changed since the last successful
 * install (`composer install --no-dev`), then applies any pending SQL migration in
 * database/migrations/ (see MigrationService — safe/idempotent by design, never
 * destructive on data). A failing or missing Composer never blocks the deploy: the
 * previous vendor/ stays in place and the outcome is logged and returned to GitHub
 * (visible in the webhook's "Recent Deliveries", useful without server access).
 * The handler is **fail-closed**: without GITHUB_WEBHOOK_SECRET set in .env it
 * returns 503 and does nothing.
 */
class DeployController
{
    public function pull(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $secret = (string) ($_ENV['GITHUB_WEBHOOK_SECRET'] ?? '');
        if ($secret === '') {
            return $this->reply($response, 503, ['error' => 'deploy webhook not configured']);
        }

        $rawBody   = (string) $request->getBody();
        $sigHeader = $request->getHeaderLine('X-Hub-Signature-256');
        $expected  = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
        if ($sigHeader === '' || !hash_equals($expected, $sigHeader)) {
            return $this->reply($response, 403, ['error' => 'invalid signature']);
        }

        // ping events are sent by GitHub when the webhook is created — answer pong.
        $event = $request->getHeaderLine('X-GitHub-Event');
        if ($event === 'ping') {
            return $this->reply($response, 200, ['ok' => true, 'pong' => true]);
        }
        if ($event !== 'push') {
            return $this->reply($response, 200, ['ok' => true, 'skipped_event' => $event]);
        }

        // React only to pushes on the configured branch (default: main).
        $branch  = (string) ($_ENV['GITHUB_WEBHOOK_BRANCH'] ?? 'main');
        $payload = json_decode($rawBody, true);
        $ref     = is_array($payload) ? ($payload['ref'] ?? '') : '';
        if ($ref !== "refs/heads/{$branch}") {
            return $this->reply($response, 200, ['ok' => true, 'skipped_ref' => $ref]);
        }

        // Ensure exec() is available — some shared hosts disable it.
        if (!function_exists('exec')) {
            return $this->reply($response, 500, ['error' => 'exec() is disabled on this server']);
        }

        // Composer può richiedere più dei ~10 s che GitHub aspetta: il deploy continua anche
        // se GitHub chiude la connessione.
        ignore_user_abort(true);
        @set_time_limit(600);

        $root = dirname(__DIR__, 2);
        $cmd  = sprintf(
            'cd %s && git pull --ff-only origin %s 2>&1',
            escapeshellarg($root),
            escapeshellarg($branch),
        );

        $output = [];
        $rc     = 0;
        @exec($cmd, $output, $rc);

        @file_put_contents(
            $root . '/logs/deploy.log',
            sprintf("[%s] git pull rc=%d branch=%s\n%s\n\n",
                date('c'), $rc, $branch, implode("\n", $output)),
            FILE_APPEND,
        );

        if ($rc !== 0) {
            // Don't leak the raw git output to the caller — keep it in the log.
            return $this->reply($response, 500, ['error' => 'pull failed', 'rc' => $rc]);
        }

        $composer   = $this->installDependencies($root);
        $migrations = $this->runMigrations($root);

        return $this->reply($response, 200, [
            'ok'         => true,
            'branch'     => $branch,
            'composer'   => $composer,
            'migrations' => $migrations,
        ]);
    }

    /**
     * `composer install --no-dev` solo se composer.lock è cambiato dall'ultima installazione
     * riuscita (impronta salvata in storage/deploy/, mai toccata dal deploy). Non fa mai fallire
     * il deploy: senza Composer, senza exec o con un errore (per esempio PHP troppo vecchio per
     * i requisiti) vendor/ resta com'era e l'esito viene registrato.
     *
     * @return array{status:string, detail?:string}
     */
    private function installDependencies(string $root): array
    {
        $lockFile = $root . '/composer.lock';
        if (!is_file($lockFile)) {
            return ['status' => 'skipped', 'detail' => 'composer.lock assente'];
        }
        $hash       = (string) hash_file('sha256', $lockFile);
        $markerDir  = $root . '/storage/deploy';
        $markerFile = $markerDir . '/composer-lock.sha256';
        if (is_file($root . '/vendor/autoload.php') && trim((string) @file_get_contents($markerFile)) === $hash) {
            return ['status' => 'unchanged'];
        }

        $bin = $this->composerCommand($root);
        if ($bin === null) {
            $result = ['status' => 'not_found', 'detail' => 'Composer non trovato: imposta COMPOSER_BIN nel .env o esegui composer install a mano'];
            $this->logDeploy($root, 'composer ' . $result['status'] . ': ' . $result['detail']);
            return $result;
        }

        // Composer vuole una HOME scrivibile: sotto storage/, fuori dal repository
        $home = $markerDir . '/composer-home';
        if (!is_dir($home)) {
            @mkdir($home, 0750, true);
        }
        $cmd = sprintf(
            'cd %s && HOME=%s COMPOSER_HOME=%s %s install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader 2>&1',
            escapeshellarg($root), escapeshellarg($home), escapeshellarg($home), $bin,
        );
        $output = [];
        $rc     = 0;
        @exec($cmd, $output, $rc);
        $tail = implode("\n", array_slice($output, -15));
        $this->logDeploy($root, "composer install rc={$rc}\n{$tail}");

        if ($rc !== 0) {
            // Solo l'ultima riga utile verso GitHub: il dettaglio completo resta nel log
            $last = '';
            foreach (array_reverse($output) as $line) {
                if (trim($line) !== '') { $last = trim($line); break; }
            }
            return ['status' => 'failed', 'detail' => mb_substr($last, 0, 300)];
        }
        @file_put_contents($markerFile, $hash . "\n");
        return ['status' => 'installed'];
    }

    /** Comando per lanciare Composer: COMPOSER_BIN dal .env, `composer` nel PATH o composer.phar nel progetto. */
    private function composerCommand(string $root): ?string
    {
        $configured = trim((string) ($_ENV['COMPOSER_BIN'] ?? ''));
        if ($configured !== '') {
            return escapeshellarg($configured);
        }
        $found = $this->which('composer');
        if ($found !== '') {
            return escapeshellarg($found);
        }
        if (is_file($root . '/composer.phar')) {
            $php = $this->which('php');
            return $php !== '' ? escapeshellarg($php) . ' ' . escapeshellarg($root . '/composer.phar') : null;
        }
        return null;
    }

    /** Percorso di un eseguibile nel PATH, '' se assente (exec è già verificato all'inizio del deploy). */
    private function which(string $name): string
    {
        $out = [];
        @exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $out);
        return trim($out[0] ?? '');
    }

    private function logDeploy(string $root, string $text): void
    {
        @file_put_contents($root . '/logs/deploy.log', sprintf("[%s] %s\n\n", date('c'), $text), FILE_APPEND);
    }

    /**
     * Applica le migrazioni pendenti dopo il pull. Non fa fallire il deploy
     * se una migrazione ha un problema: il codice è già aggiornato, l'errore
     * viene loggato per intervento manuale invece di rispondere 500 a GitHub.
     *
     * @return array<string,mixed>
     */
    private function runMigrations(string $root): array
    {
        try {
            $result = (new MigrationService)->applyPending();
        } catch (\Throwable $e) {
            $result = ['applied' => [], 'skipped_historical' => [], 'errors' => ['bootstrap' => $e->getMessage()]];
        }

        if (!empty($result['applied']) || !empty($result['skipped_historical']) || !empty($result['errors'])) {
            @file_put_contents(
                $root . '/logs/deploy.log',
                sprintf("[%s] migrations applied=%s skipped_historical=%s errors=%s\n",
                    date('c'),
                    implode(',', $result['applied']),
                    implode(',', $result['skipped_historical']),
                    json_encode($result['errors'], JSON_UNESCAPED_UNICODE),
                ),
                FILE_APPEND,
            );
        }

        return $result;
    }

    /** @param array<string,mixed> $data */
    private function reply(Response $response, int $status, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
