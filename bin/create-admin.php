#!/usr/bin/env php
<?php
/**
 * Crea un amministratore con accesso locale (email + password) direttamente nel database.
 *
 * Serve per il primo accesso quando l'installazione non è stata fatta con gli installer
 * (che lo creano da soli), oppure per recuperare l'accesso se nessun admin può più entrare.
 * Gli accessi OAuth (Google, Meta, Microsoft) restano facoltativi e si aggiungono dopo.
 *
 * Uso (dalla root del progetto, con il .env già configurato):
 *   php bin/create-admin.php
 *
 * Chiede nome, email e password (la password non viene mostrata a schermo).
 */
declare(strict_types=1);

use ModerationHub\Install\FirstAdmin;

require __DIR__ . '/../vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->load();

/** Legge una riga da tastiera; con $hidden non mostra ciò che si scrive (se il terminale lo consente). */
function ask(string $label, bool $hidden = false): string
{
    echo $label;
    $tty = $hidden && function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        echo "\n";
    }
    return trim($line === false ? '' : $line);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $_ENV['DB_HOST'] ?? 'localhost', $_ENV['DB_PORT'] ?? '3306', $_ENV['DB_DATABASE'] ?? ''),
        (string) ($_ENV['DB_USERNAME'] ?? ''),
        (string) ($_ENV['DB_PASSWORD'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
} catch (PDOException $e) {
    fwrite(STDERR, "Connessione al database non riuscita: {$e->getMessage()}\n");
    exit(1);
}

if (FirstAdmin::hasUsers($pdo)) {
    echo "Nel database esistono già degli utenti.\n";
    if (strtolower(ask('Creare comunque un nuovo amministratore? [s/N] ')) !== 's') {
        echo "Nessuna modifica.\n";
        exit(0);
    }
}

$name     = ask('Nome: ');
$email    = ask('Email: ');
$password = ask('Password (almeno ' . FirstAdmin::MIN_PASSWORD . ' caratteri): ', true);
$confirm  = ask('Ripeti la password: ', true);

$errors = FirstAdmin::validate($name, $email, $password, $confirm);
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

try {
    $id = FirstAdmin::create($pdo, $name, $email, $password);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo "Amministratore creato (ID {$id}). Accedi su " . rtrim((string) ($_ENV['APP_URL'] ?? ''), '/') . " con email e password.\n";
