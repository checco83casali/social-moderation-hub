#!/usr/bin/env php
<?php
/**
 * Moderation Hub — Installation Script
 * 
 * Run once after deploying:
 *   php install.php
 * 
 * MIT License
 */

declare(strict_types=1);

define('MH_VERSION', '2.3.2');

echo <<<BANNER

╔═══════════════════════════════════════════════╗
║     Moderation Hub  v2.3.2  — Installer       ║
║     MIT License                               ║
╚═══════════════════════════════════════════════╝

BANNER;

// ── Step 1: Check PHP version ──────────────────────────────────────
step('Checking PHP version');
if (PHP_VERSION_ID < 80300) {
    fail('PHP 8.3 or higher is required. Current: ' . PHP_VERSION);
}
ok('PHP ' . PHP_VERSION);

// ── Step 2: Check extensions ───────────────────────────────────────
step('Checking required PHP extensions');
$required = ['pdo', 'pdo_mysql', 'mbstring', 'json', 'openssl', 'curl'];
$missing  = [];
foreach ($required as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = $ext;
    }
}
if ($missing) {
    fail('Missing extensions: ' . implode(', ', $missing));
}
ok('All extensions present');

// ── Step 3: Check Composer ─────────────────────────────────────────
step('Checking Composer dependencies');
if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
    warn('vendor/ not found. Running: composer install');
    passthru('composer install --no-dev --optimize-autoloader', $code);
    if ($code !== 0) {
        fail('composer install failed. Fix errors above and re-run.');
    }
}
ok('Composer dependencies ready');
require __DIR__ . '/vendor/autoload.php';

// ── Step 4: .env setup ────────────────────────────────────────────
step('Checking environment configuration');
if (!file_exists(__DIR__ . '/.env')) {
    if (!file_exists(__DIR__ . '/.env.example')) {
        fail('.env.example not found.');
    }
    copy(__DIR__ . '/.env.example', __DIR__ . '/.env');
    warn('.env created from .env.example — PLEASE EDIT IT BEFORE CONTINUING');
    echo "\n  Open .env and fill in:\n";
    echo "  - DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD\n";
    echo "  - ANTHROPIC_API_KEY\n";
    echo "  - META_APP_ID, META_APP_SECRET\n";
    echo "  - OAuth credentials (Google/Meta/Microsoft) — optional, leave empty for local login only\n";
    echo "  - APP_URL and APP_SECRET\n\n";

    if (!confirm('Have you filled in .env?')) {
        echo "  Run this installer again when ready.\n\n";
        exit(0);
    }
}
ok('.env present');

// Load .env
$raw = preg_replace('/^\s*[#;].*$/m', '', file_get_contents(__DIR__ . '/.env'));
$env = parse_ini_string($raw, false, INI_SCANNER_RAW);
foreach ($env as $k => $v) {
    $_ENV[$k] = $v;
    putenv("{$k}={$v}");
}

// Validate critical keys
$criticalKeys = ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'ANTHROPIC_API_KEY', 'APP_SECRET', 'APP_URL', 'META_APP_ID', 'META_APP_SECRET'];
foreach ($criticalKeys as $key) {
    if (empty($_ENV[$key]) || str_contains($_ENV[$key] ?? '', 'your_')) {
        fail("'{$key}' is not configured in .env");
    }
}
ok('Environment validated');

// ── Step 5: Database connection ────────────────────────────────────
step('Testing database connection');
try {
    $pdo = new PDO(
        "mysql:host={$_ENV['DB_HOST']};port=" . ($_ENV['DB_PORT'] ?? 3306) . ";charset=utf8mb4",
        $_ENV['DB_USERNAME'],
        $_ENV['DB_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    fail('Cannot connect to MySQL: ' . $e->getMessage());
}
ok("Connected to MySQL on {$_ENV['DB_HOST']}");

// ── Step 6: Create / migrate database ─────────────────────────────
step("Setting up database '{$_ENV['DB_DATABASE']}'");

// Create DB if not exists
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$_ENV['DB_DATABASE']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$_ENV['DB_DATABASE']}`");

// Check if already migrated
$tables = $pdo->query("SHOW TABLES LIKE 'admin_users'")->fetchAll();
if (!empty($tables)) {
    warn('Tables already exist — skipping migration (run manually if schema changed)');
} else {
    $sql = file_get_contents(__DIR__ . '/database/migrations/001_initial_schema.sql');
    // Split on statement delimiter and execute each
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if (!empty($statement)) {
            try {
                $pdo->exec($statement);
            } catch (PDOException $e) {
                // Ignore "already exists" errors from IF NOT EXISTS
                if ($e->getCode() !== '42S01') {
                    warn("SQL warning: " . $e->getMessage());
                }
            }
        }
    }
    ok('Database schema created');
}

// ── Step 7: Secrets — generate if default, then validate ───────────
step('Checking secrets');

// Auto-generate APP_SECRET if still the placeholder.
if ($_ENV['APP_SECRET'] === 'change_this_to_a_random_secret_64chars') {
    setEnvValue('APP_SECRET', bin2hex(random_bytes(32)));
    ok('Generated new APP_SECRET (saved to .env)');
}

// Auto-generate the webhook verify token if missing or still the placeholder.
$vt = $_ENV['META_WEBHOOK_VERIFY_TOKEN'] ?? '';
if ($vt === '' || $vt === 'change_this_to_a_random_verify_token') {
    setEnvValue('META_WEBHOOK_VERIFY_TOKEN', bin2hex(random_bytes(24)));
    ok('Generated new META_WEBHOOK_VERIFY_TOKEN (saved to .env)');
}

// Validate strength and uniqueness — these MUST be distinct, strong values.
if (strlen($_ENV['APP_SECRET']) < 32) {
    fail('APP_SECRET is too short — use at least 32 characters (64 hex recommended).');
}
$appSecret   = $_ENV['APP_SECRET'];
$verifyToken = $_ENV['META_WEBHOOK_VERIFY_TOKEN'] ?? '';
$metaSecret  = $_ENV['META_APP_SECRET'] ?? '';
if ($appSecret === $verifyToken) {
    fail('APP_SECRET must NOT equal META_WEBHOOK_VERIFY_TOKEN (the verify token is exposed in URLs/logs — reusing it lets anyone forge admin sessions).');
}
if ($appSecret === $metaSecret) {
    fail('APP_SECRET must NOT equal META_APP_SECRET — keep secrets distinct.');
}
ok('Secrets validated (present, strong, distinct)');

// ── Step 8: Logs directory ────────────────────────────────────────
step('Checking logs directory');
$logsDir = __DIR__ . '/logs';
if (!is_dir($logsDir)) {
    mkdir($logsDir, 0755, true);
}
if (!is_writable($logsDir)) {
    warn("Logs directory not writable. Run: chmod 755 {$logsDir}");
} else {
    ok('Logs directory ready');
}

// ── Step 9: First administrator (local login) ─────────────────────
step('First administrator (local login)');
$adminEmail = '';
if (\ModerationHub\Install\FirstAdmin::hasUsers($pdo)) {
    ok('Users already exist — no new administrator created');
} elseif (!(function_exists('posix_isatty') && posix_isatty(STDIN))) {
    warn('Non-interactive run: create the first administrator with  php bin/create-admin.php');
} else {
    echo "  The first login is local (email + password). Google/Meta/Microsoft OAuth is optional and can be added later.\n";
    while (true) {
        $name     = prompt('Name');
        $email    = prompt('Email');
        $password = prompt('Password (min ' . \ModerationHub\Install\FirstAdmin::MIN_PASSWORD . ' characters)', true);
        $confirm  = prompt('Repeat password', true);
        $errors   = \ModerationHub\Install\FirstAdmin::validate($name, $email, $password, $confirm);
        if ($errors === []) {
            try {
                \ModerationHub\Install\FirstAdmin::create($pdo, $name, $email, $password);
                $adminEmail = mb_strtolower($email);
                ok("Administrator {$adminEmail} created");
                break;
            } catch (\Throwable $e) {
                $errors = [$e->getMessage()];
            }
        }
        foreach ($errors as $e) warn($e);
    }
}

// Lock: l'installer web (public/install.php) non deve più partire
if (@file_put_contents(__DIR__ . '/.installed', date('c') . " installed via CLI installer\n") === false) {
    warn('Cannot create .installed — delete public/install.php from the server');
}

// ── Done ──────────────────────────────────────────────────────────
echo "\n" . str_repeat('─', 50) . "\n";
echo "  ✅  Installation complete!\n\n";
echo "  Next steps:\n";
echo "  1. Point your web server document root → public/\n";
echo "  2. Set up Meta webhook at: {$_ENV['APP_URL']}/webhook/meta\n";
echo "     Verify Token (use this exact value in the Meta dashboard):\n";
echo "       {$_ENV['META_WEBHOOK_VERIFY_TOKEN']}\n";
echo "  3. Open {$_ENV['APP_URL']} and log in with the local administrator\n";
echo $adminEmail !== '' ? "     ({$adminEmail}); OAuth providers are optional\n" : "     (create one with: php bin/create-admin.php)\n";
echo "  4. Connect a Facebook Page from the dashboard\n\n";

echo "  ⚠  PRODUCTION HARDENING (do NOT skip):\n";
echo "     - Restrict everything except /webhook/meta to internal IPs.\n";
echo "     - Set OAUTH_ALLOWED_EMAIL_DOMAINS so only your org can log in.\n";
echo "     - Enforce HTTPS; schedule bin/retention-purge.php if using retention.\n";
echo "     Full guide: docs/deployment-security.md\n\n";

// ── Helpers ───────────────────────────────────────────────────────

function step(string $label): void
{
    echo "  › {$label}… ";
}

/** Write (or replace) a key in .env and update the live environment. */
function setEnvValue(string $key, string $value): void
{
    $path    = __DIR__ . '/.env';
    $content = file_get_contents($path);
    $line    = "{$key}={$value}";
    $pattern = '/^' . preg_quote($key, '/') . '=.*/m';
    if (preg_match($pattern, $content)) {
        // addcslashes protects $ and \ in the replacement string.
        $content = preg_replace($pattern, addcslashes($line, '\\$'), $content, 1);
    } else {
        $content = rtrim($content, "\n") . "\n{$line}\n";
    }
    file_put_contents($path, $content);
    $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}

function ok(string $msg): void
{
    echo "✓ {$msg}\n";
}

function warn(string $msg): void
{
    echo "\n  ⚠  {$msg}\n  ";
}

function fail(string $msg): never
{
    echo "\n  ✖  ERROR: {$msg}\n\n";
    exit(1);
}

function prompt(string $label, bool $hidden = false): string
{
    echo "  > {$label}: ";
    if ($hidden) shell_exec('stty -echo');
    $line = fgets(STDIN);
    if ($hidden) { shell_exec('stty echo'); echo "\n"; }
    return trim($line === false ? '' : $line);
}

function confirm(string $question): bool
{
    echo "\n  ? {$question} [y/N] ";
    $answer = strtolower(trim(fgets(STDIN)));
    return $answer === 'y' || $answer === 'yes';
}
