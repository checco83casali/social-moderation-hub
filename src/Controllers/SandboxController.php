<?php
// src/Controllers/SandboxController.php
declare(strict_types=1);

namespace ModerationHub\Controllers;

use Illuminate\Database\Capsule\Manager as DB;
use Monolog\Logger;
use ModerationHub\Services\AuditService;
use ModerationHub\Services\BanService;
use ModerationHub\Services\ClaudeService;
use ModerationHub\Services\LicenseService;
use ModerationHub\Services\ModerationService;
use ModerationHub\Services\PushService;
use ModerationHub\Services\SandboxMetaGraphService;
use ModerationHub\Services\SandboxPostContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

/**
 * Test della moderazione (Enterprise, solo admin): un post e un commento fittizi attraversano la
 * pipeline VERA (ModerationService::processWebhookComment, con le impostazioni globali) e si vede
 * l'esito. Le chiamate all'AI sono reali (e fatturate); tutto il resto è isolato:
 *   - le scritture sul database avvengono in una transazione che viene SEMPRE annullata;
 *   - Facebook è simulato (SandboxMetaGraphService): le azioni vengono solo registrate;
 *   - le notifiche push sono disattivate.
 * Solo i consumi dell'API (tabella api_usage) vengono conservati, perché il costo è reale.
 */
class SandboxController
{
    private const MAX_COMMENT = 4000;
    private const MAX_POST    = 3000;

    public function __construct(
        private readonly ClaudeService  $claude,
        private readonly BanService     $ban,
        private readonly LicenseService $license,
        private readonly Logger         $logger,
    ) {}

    // ── POST /api/sandbox/moderate  { post?: string, comment: string } ──
    public function moderate(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }
        if (!$this->license->canUseSandbox()) {
            return $this->json($response, ['error' => 'Enterprise license required', 'feature' => 'sandbox'], 403);
        }

        $body     = (array) $request->getParsedBody();
        $comment  = trim((string) ($body['comment'] ?? ''));
        $postText = trim((string) ($body['post'] ?? ''));
        if ($comment === '') {
            return $this->json($response, ['error' => 'Scrivi un commento da provare.'], 422);
        }
        if (mb_strlen($comment) > self::MAX_COMMENT || mb_strlen($postText) > self::MAX_POST) {
            return $this->json($response, ['error' => 'Testo troppo lungo.'], 422);
        }

        /** @var \stdClass|null $page */
        $page = DB::table('connected_pages')->where('is_active', 1)->orderBy('id')->first()
            ?? DB::table('connected_pages')->orderBy('id')->first();
        if (!$page) {
            return $this->json($response, ['error' => 'Collega prima una pagina Facebook: serve per la moderazione.'], 422);
        }
        $pageArr = (array) $page;
        $pageArr['page_access_token'] = 'sandbox-token'; // il token reale non esce mai

        $meta    = new SandboxMetaGraphService();
        $postCtx = new SandboxPostContext($this->claude, $meta, $this->license, $postText !== '' ? $postText : null);
        $service = new ModerationService($this->claude, $this->ban, $meta, $postCtx, $this->license, $this->logger);

        $rand = bin2hex(random_bytes(6));
        $wh   = [
            'id'      => "sandbox_{$rand}",
            'verb'    => 'add',
            'message' => $comment,
            'post_id' => "sandbox_post_{$rand}",
            'from'    => ['id' => "sandbox_user_{$rand}", 'name' => 'Utente di prova'],
        ];

        $action = [];
        $row    = null;
        $log    = null;
        $usage  = [];
        $ms     = 0;
        $error  = null;

        $conn = DB::connection();
        PushService::suppress(true);
        $conn->beginTransaction();
        try {
            // Come in produzione, con le impostazioni GLOBALI: niente override per pagina,
            // e la modalità sviluppo spenta così le azioni previste compaiono nel risultato.
            try { DB::table('page_settings')->where('page_id', $page->id)->delete(); } catch (\Throwable) {}
            DB::table('app_settings')->where('key', 'dev_mode')->update(['value' => '0']);
            $usageFrom = (int) (DB::table('api_usage')->max('id') ?? 0);

            $t0     = hrtime(true);
            $action = $service->processWebhookComment($wh, $pageArr);
            $ms     = (int) ((hrtime(true) - $t0) / 1e6);

            /** @var \stdClass|null $row */
            $row = DB::table('comments')->where('platform_comment_id', $wh['id'])->first();
            /** @var \stdClass|null $log */
            $log = $row ? DB::table('moderation_log')->where('comment_id', $row->id)->orderByDesc('id')->first() : null;
            $usage = DB::table('api_usage')->where('id', '>', $usageFrom)->orderBy('id')->get()
                ->map(fn($u) => (array) $u)->all();
        } catch (\Throwable $e) {
            $this->logger->error('[Sandbox] ' . $e->getMessage());
            $error = $e->getMessage();
        } finally {
            if ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            PushService::suppress(false);
        }

        if ($error !== null) {
            return $this->json($response, ['error' => 'La prova non è riuscita: ' . $error], 500);
        }

        // I consumi dell'API sono reali: si conservano (le righe erano nella transazione annullata).
        $total = 0.0;
        $calls = [];
        foreach ($usage as $u) {
            $calls[] = [
                'type'  => $u['call_type'], 'model' => $u['model'],
                'in'    => (int) $u['input_tokens'], 'out' => (int) $u['output_tokens'],
                'searches' => (int) ($u['web_searches'] ?? 0), 'cost' => $u['cost_usd'] !== null ? (float) $u['cost_usd'] : null,
            ];
            $total += (float) ($u['cost_usd'] ?? 0);
            unset($u['id']);
            try { DB::table('api_usage')->insert($u); } catch (\Throwable) {}
        }
        AuditService::log($auth, 'sandbox.run', ['comment_chars' => mb_strlen($comment)]);

        $decode = fn($v) => $v !== null && $v !== '' ? (json_decode((string) $v, true) ?: []) : [];
        return $this->json($response, [
            'action'           => (string) ($action['action'] ?? ''),
            'action_detail'    => array_diff_key($action, ['action' => 1, 'comment_id' => 1, 'user_id' => 1]),
            'comment_status'   => $row->status ?? null,
            'post_context_used' => $postText !== '' && $postCtx->forPost($pageArr, '') !== null,
            'ai' => $log ? [
                'stage'         => $log->stage,
                'decision'      => $log->ai_decision,
                'confidence'    => $log->ai_confidence !== null ? (float) $log->ai_confidence : null,
                'reason'        => $log->ai_reason,
                'public_reason' => $log->ai_public_reason,
                'categories'    => $decode($log->ai_categories),
                'severity'      => $log->ai_severity,
                'model'         => $log->ai_model,
                'fact_check'    => [
                    'suggested'  => (bool) $log->ai_fact_check_suggested,
                    'draft'      => $log->ai_fact_check_draft,
                    'confidence' => $log->ai_fact_check_confidence !== null ? (float) $log->ai_fact_check_confidence : null,
                    'sources'    => $decode($log->ai_fact_check_sources),
                ],
                'whataboutism'  => [
                    'suggested'  => (bool) $log->ai_whataboutism_suggested,
                    'draft'      => $log->ai_whataboutism_draft,
                    'confidence' => $log->ai_whataboutism_confidence !== null ? (float) $log->ai_whataboutism_confidence : null,
                ],
            ] : null,
            'facebook'         => $meta->plannedActions(),
            'calls'            => $calls,
            'cost_usd'         => round($total, 6),
            'duration_ms'      => $ms,
        ], 200);
    }

    private function json(Response $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
