<?php
// src/Install/FirstAdmin.php
declare(strict_types=1);

namespace ModerationHub\Install;

use PDO;

/**
 * Primo amministratore con accesso locale (email + password), creato dagli installer o da
 * bin/create-admin.php. Usa PDO direttamente perché gira prima che l'app sia configurata.
 * Gli accessi OAuth (Google, Meta, Microsoft) sono facoltativi e si aggiungono dopo.
 */
final class FirstAdmin
{
    /** Lunghezza minima della password del primo admin (più alta del minimo per gli altri utenti). */
    public const MIN_PASSWORD = 12;

    /** True se nella tabella esiste già almeno un utente. */
    public static function hasUsers(PDO $pdo): bool
    {
        $stmt = $pdo->query('SELECT COUNT(*) FROM admin_users');
        return $stmt !== false && (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Controlla i dati inseriti; restituisce gli errori in italiano (lista vuota = tutto a posto).
     *
     * @return list<string>
     */
    public static function validate(string $name, string $email, string $password, string $confirm): array
    {
        $errors = [];
        if (trim($name) === '') {
            $errors[] = "Inserisci il nome dell'amministratore.";
        }
        if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = "L'email dell'amministratore non è valida.";
        }
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            $errors[] = 'La password deve avere almeno ' . self::MIN_PASSWORD . ' caratteri.';
        }
        if ($password !== $confirm) {
            $errors[] = 'Le due password non coincidono.';
        }
        return $errors;
    }

    /**
     * Crea l'amministratore con accesso locale. Lancia un'eccezione se l'email esiste già.
     *
     * @return int ID del nuovo utente
     */
    public static function create(PDO $pdo, string $name, string $email, string $password): int
    {
        $email = mb_strtolower(trim($email));
        $check = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE email = ?');
        $check->execute([$email]);
        if ((int) $check->fetchColumn() > 0) {
            throw new \RuntimeException("Esiste già un utente con l'email {$email}.");
        }

        $now  = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'INSERT INTO admin_users (name, email, password_hash, must_change_password, role, is_active, created_at, updated_at)
             VALUES (?, ?, ?, 0, \'admin\', 1, ?, ?)'
        );
        $stmt->execute([trim($name), $email, password_hash($password, PASSWORD_BCRYPT), $now, $now]);
        return (int) $pdo->lastInsertId();
    }
}
