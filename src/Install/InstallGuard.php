<?php
// src/Install/InstallGuard.php
declare(strict_types=1);

namespace ModerationHub\Install;

use PDO;
use PDOException;

/**
 * Decide se l'installer web può partire. Il file di lock da solo non basta (installazioni
 * fatte a mano o con versioni precedenti dell'installer CLI non ce l'hanno): si controllano
 * anche il .env e il database. Nel dubbio si blocca.
 * Non dipende da Composer: public/install.php lo carica anche senza vendor/.
 */
final class InstallGuard
{
    public const LOCK_FILE = '.installed';

    /** Valori di esempio di .env.example: non contano come configurazione. */
    private const PLACEHOLDERS = [
        'https://yourdomain.com',
        'change_this_to_a_random_secret_64chars',
        'change_this_to_a_random_verify_token',
        'your_db_user',
        'your_db_password',
        'your_anthropic_api_key',
        'your_meta_app_id',
        'your_meta_app_secret',
    ];

    /** Se una di queste chiavi ha un valore vero, l'installazione è già configurata. */
    private const SECRET_KEYS = [
        'APP_SECRET', 'META_WEBHOOK_VERIFY_TOKEN', 'DB_USERNAME', 'DB_PASSWORD',
        'ANTHROPIC_API_KEY', 'META_APP_SECRET', 'OAUTH_GOOGLE_CLIENT_SECRET',
        'OAUTH_META_CLIENT_SECRET', 'OAUTH_MICROSOFT_CLIENT_SECRET', 'GITHUB_WEBHOOK_SECRET',
    ];

    /** Le sole chiavi del .env che il modulo può mostrare già compilate: nessun segreto. */
    private const PREFILL_KEYS = [
        'APP_URL', 'APP_NAME', 'APP_TIMEZONE', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'META_APP_ID',
        'OAUTH_GOOGLE_CLIENT_ID', 'OAUTH_META_CLIENT_ID', 'OAUTH_ALLOWED_EMAIL_DOMAINS', 'INTERNAL_IP_ALLOWLIST',
    ];

    /**
     * Motivo del blocco, oppure null se si può installare.
     *
     * @param (callable(array<string,string>): PDO)|null $connect sostituibile nei test
     * @return 'lock'|'unreadable'|'env'|'database'|null
     */
    public static function blockReason(string $root, ?callable $connect = null): ?string
    {
        if (file_exists($root . '/' . self::LOCK_FILE)) {
            return 'lock';
        }
        // APP_SECRET può arrivare anche dall'ambiente del server, che prevale sul .env
        if (self::isRealValue((string) getenv('APP_SECRET'))) {
            return 'env';
        }
        $path = $root . '/.env';
        if (!file_exists($path)) {
            return null;
        }
        $content = is_readable($path) ? @file_get_contents($path) : false;
        if ($content === false) {
            return 'unreadable';
        }
        $env = [];
        foreach (self::parse($content) as [$key, $value]) {
            // Ogni riga conta, anche se la chiave è ripetuta
            if (in_array($key, self::SECRET_KEYS, true) && self::isRealValue($value)) {
                return 'env';
            }
            $env[$key] = $value;
        }

        // Nel .env ci sono solo esempi: in Docker possono essere credenziali funzionanti
        if (($env['DB_DATABASE'] ?? '') === '') {
            return null;
        }
        try {
            $pdo = ($connect ?? self::connect(...))($env);
        } catch (PDOException) {
            return null;   // database non ancora pronto: è il caso normale di una prima installazione
        }
        return self::databaseHasUsers($pdo) ? 'database' : null;
    }

    /** True se il database ha già utenti (o se non si riesce a escluderlo). */
    public static function databaseHasUsers(PDO $pdo): bool
    {
        try {
            return FirstAdmin::hasUsers($pdo);
        } catch (PDOException $e) {
            return $e->getCode() !== '42S02';   // 42S02: la tabella non esiste
        }
    }

    /**
     * Valori del .env da riproporre nel modulo: solo chiavi non segrete e non di esempio.
     *
     * @return array<string,string>
     */
    public static function prefill(string $envPath): array
    {
        $content = is_readable($envPath) ? @file_get_contents($envPath) : false;
        $values  = [];
        foreach (self::parse($content === false ? '' : $content) as [$key, $value]) {
            if (in_array($key, self::PREFILL_KEYS, true) && self::isRealValue($value)) {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    private static function isRealValue(string $value): bool
    {
        return $value !== '' && !in_array($value, self::PLACEHOLDERS, true);
    }

    /**
     * Lettura tollerante del .env (parse_ini_file fallisce sui commenti con parentesi).
     *
     * @return list<array{0:string, 1:string}> coppie chiave/valore, nell'ordine del file
     */
    private static function parse(string $content): array
    {
        $pairs   = [];
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }
            $raw = trim($m[2]);
            if (preg_match('/^"((?:\\\\.|[^"\\\\])*)"/', $raw, $q)) {
                $value = stripcslashes($q[1]);
            } elseif (preg_match("/^'([^']*)'/", $raw, $q)) {
                $value = $q[1];
            } else {
                $value = trim((string) preg_replace('/(^|\s)#.*$/', '', $raw));
            }
            $pairs[] = [$m[1], $value];
        }
        return $pairs;
    }

    /** @param array<string,string> $env */
    private static function connect(array $env): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                ($env['DB_HOST'] ?? '') ?: 'localhost', ($env['DB_PORT'] ?? '') ?: '3306', $env['DB_DATABASE'] ?? ''),
            $env['DB_USERNAME'] ?? '',
            $env['DB_PASSWORD'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
        );
    }
}
