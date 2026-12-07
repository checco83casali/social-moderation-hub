<?php

declare(strict_types=1);

namespace ModerationHub\Services;

/**
 * Limite ai tentativi sulle password. Un file per chiave in storage/ratelimit (nel nome c'è solo
 * l'hash: né email né IP in chiaro). Il tentativo si conta PRIMA di verificare la password, sotto
 * lock, così richieste in parallelo non aggirano il limite.
 *
 * Se la cartella non è scrivibile il login resta possibile (si scrive un avviso nel log):
 * meglio che chiudere fuori l'amministratore per un permesso sbagliato.
 */
class LoginThrottle
{
    public const WINDOW_SECONDS = 900;

    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? __DIR__ . '/../../storage/ratelimit';
    }

    /**
     * Registra un tentativo.
     *
     * @return int 0 se è permesso, altrimenti i secondi da attendere
     */
    public function hit(string $key, int $max): int
    {
        $wait = 0;
        $this->update($key, function (array $hits) use ($max, &$wait): array {
            if ($hits !== [] && count($hits) >= $max) {
                $wait = max(1, min($hits) + self::WINDOW_SECONDS - time());
                return $hits;
            }
            $hits[] = time();
            return $hits;
        });
        return $wait;
    }

    /** Tentativo andato a buon fine: toglie l'ultimo conteggio. */
    public function forgive(string $key): void
    {
        $this->update($key, fn(array $hits): array => array_slice($hits, 0, -1));
    }

    public function clear(string $key): void
    {
        $this->update($key, fn(array $hits): array => []);
    }

    /** @param callable(list<int>): array<int> $change */
    private function update(string $key, callable $change): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            error_log('LoginThrottle: cartella non creabile ' . $this->dir);
            return;
        }
        $handle = @fopen($this->dir . '/' . hash('sha256', $key), 'c+');
        if ($handle === false) {
            error_log('LoginThrottle: file non scrivibile in ' . $this->dir);
            return;
        }
        try {
            flock($handle, LOCK_EX);
            $stored = json_decode((string) stream_get_contents($handle), true);
            $limit  = time() - self::WINDOW_SECONDS;
            $hits   = [];
            foreach (is_array($stored) ? $stored : [] as $t) {
                if (is_int($t) && $t > $limit) $hits[] = $t;
            }
            $hits = array_values($change($hits));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($hits));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->collectGarbage();
    }

    /** Ogni tanto elimina i file scaduti. */
    private function collectGarbage(): void
    {
        if (random_int(1, 100) !== 1) return;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - self::WINDOW_SECONDS) @unlink($file);
        }
    }
}
