<?php
// src/Services/PostExcerptService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Illuminate\Database\Capsule\Manager as DB;
use Monolog\Logger;

/**
 * Inizio del testo del post, mostrato accanto ai commenti in coda di revisione.
 *
 * Indipendente da PostContextService: nessuna licenza, nessuna AI. Il testo del post è
 * pubblico (non sono dati dei commentatori) e viene letto da Facebook UNA volta per post
 * (`getPost`), ridotto a MAX_CHARS caratteri e salvato in `post_excerpts`.
 *
 * - Mai bloccante: qualunque errore → null e la moderazione procede come prima.
 * - Nessuna chiamata a Facebook in dev mode, senza token, o con l'impostazione
 *   `queue_post_excerpt_words` a 0.
 * - Il troncamento per parole si fa al momento di mostrare (truncateWords), così cambiare
 *   l'impostazione non richiede di rileggere i post.
 * - Il testo viene da Facebook: va trattato come NON fidato anche dall'interfaccia.
 */
class PostExcerptService
{
    public const SETTING_KEY     = 'queue_post_excerpt_words';
    public const DEFAULT_WORDS   = 25;
    public const MAX_WORDS       = 100;
    public const MAX_CHARS       = 400;   // lunghezza massima salvata
    public const NO_TEXT         = '(post senza testo)';

    /** Post mancanti riempiti al massimo per ogni richiesta di caricamento di una coda. */
    public const LAZY_FILL_CAP   = 5;
    private const LAZY_TIMEOUT   = 3.0;   // secondi massimi per singola chiamata durante il caricamento della coda
    private const LAZY_BUDGET    = 4.0;   // secondi totali per il riempimento pigro di una richiesta
    private const LAZY_MIN_LEFT  = 0.3;   // sotto questo tempo residuo non si parte con un'altra chiamata
    private const HOOK_TIMEOUT   = 2.0;   // secondi per la chiamata dopo l'arrivo di un commento
    private const FAILED_RETRY_MIN = 15;  // minuti prima di ritentare un post fallito
    private const PENDING_STALE  = 60;    // secondi dopo cui una lettura 'pending' si considera abbandonata

    public function __construct(
        private readonly MetaGraphService $meta,
        private ?Logger $logger = null,
    ) {}

    /** Numero di parole mostrate (0..MAX_WORDS, predefinito 25; 0 = funzione spenta). */
    public function words(): int
    {
        try {
            $v = DB::table('app_settings')->where('key', self::SETTING_KEY)->value('value');
        } catch (\Throwable) {
            return self::DEFAULT_WORDS;
        }
        return self::normalizeWords($v);
    }

    /** Valore dell'impostazione → intero 0..MAX_WORDS (assente o non numerico = predefinito). */
    public static function normalizeWords(mixed $v): int
    {
        if ($v === null || !preg_match('/^\d+$/', trim((string) $v))) return self::DEFAULT_WORDS;
        return max(0, min(self::MAX_WORDS, (int) $v));
    }

    /**
     * Estratto salvato del post (massimo MAX_CHARS caratteri); se manca lo legge da Facebook
     * con una sola chiamata e lo salva. null se spento, non disponibile o in caso di errore.
     *
     * @param array<string,mixed> $page Riga di connected_pages (serve id + page_access_token)
     */
    public function forPost(array $page, string $platformPostId): ?string
    {
        try {
            if ($platformPostId === '' || $this->words() === 0) return null;
            $row = DB::table('post_excerpts')->where('platform_post_id', $platformPostId)->first();
            if ($row && !$this->isRetryable($row)) return $this->shown($row);
            if ($this->devMode() || empty($page['page_access_token']) || empty($page['id'])) {
                return $row ? $this->shown($row) : null;
            }
            if (!$this->claim((int) $page['id'], $platformPostId, $row)) return null;
            return $this->fetchAndStore((int) $page['id'], (string) $page['page_access_token'], $platformPostId, self::HOOK_TIMEOUT);
        } catch (\Throwable $e) {
            $this->logger?->info('Post excerpt: ' . $this->safe($e->getMessage()));
            return null;
        }
    }

    /**
     * Aggiunge `post_excerpt` (stringa già ridotta alle parole impostate, o null) a ogni
     * elemento. Una sola lettura per pagina di risultati; con $fill riempie al massimo
     * LAZY_FILL_CAP post mancanti con chiamate a tempo limitato. Mai errori verso l'utente.
     *
     * @param  array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    public function attach(array $items, bool $fill = false): array
    {
        $words = 0;
        $map   = [];
        try {
            $words = $this->words();
            $ids = array_values(array_unique(array_filter(array_map(
                fn($i) => (string) ($i['platform_post_id'] ?? ''), $items
            ))));
            if ($words > 0 && $ids !== []) {
                $rows = DB::table('post_excerpts')->whereIn('platform_post_id', $ids)->get()->keyBy('platform_post_id');
                if ($fill && !$this->devMode()) {
                    // La sessione non serve più (nessun codice di queste liste la scrive): si rilascia il
                    // blocco per non serializzare le altre richieste dello stesso utente durante le chiamate.
                    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                    $rows = $this->fillMissing($ids, $rows);
                }
                foreach ($rows as $id => $row) {
                    $e = $this->shown($row);
                    if ($e !== null) $map[(string) $id] = $e;
                }
            }
        } catch (\Throwable $e) {
            $this->logger?->info('Post excerpt (lista): ' . $this->safe($e->getMessage()));
            $map = [];
        }
        foreach ($items as &$it) {
            $e = $map[(string) ($it['platform_post_id'] ?? '')] ?? null;
            $it['post_excerpt'] = $e !== null && $words > 0 ? self::truncateWords($e, $words) : null;
        }
        return $items;
    }

    /**
     * @param  string[] $ids
     * @param  \Illuminate\Support\Collection<string,\stdClass> $rows
     * @return \Illuminate\Support\Collection<string,\stdClass>
     */
    private function fillMissing(array $ids, $rows)
    {
        $todo = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if (!$row || $this->isRetryable($row)) $todo[] = $id;
        }
        if ($todo === []) return $rows;
        $todo = array_slice($todo, 0, self::LAZY_FILL_CAP);

        // Una riga per post: pagina e token del primo commento reale (non dev) del post.
        $pages = DB::table('comments as c')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->whereIn('c.platform_post_id', $todo)
            ->where('c.is_dev', 0)
            ->whereNotNull('cp.page_access_token')
            ->where('cp.page_access_token', '<>', '')
            ->orderBy('c.id')
            ->get(['c.platform_post_id', 'cp.id as page_id', 'cp.page_access_token'])
            ->unique('platform_post_id')
            ->keyBy('platform_post_id');

        $deadline = microtime(true) + self::LAZY_BUDGET;
        $fetched  = false;
        foreach ($todo as $id) {
            $p = $pages->get($id);
            $left = $deadline - microtime(true);
            if ($left < self::LAZY_MIN_LEFT) break;   // i post non tentati restano senza riga: al giro dopo
            if (!$p) continue;
            if (!$this->claim((int) $p->page_id, $id, $rows->get($id))) continue;
            $this->fetchAndStore((int) $p->page_id, (string) $p->page_access_token, $id, min(self::LAZY_TIMEOUT, $left));
            $fetched = true;
        }
        return $fetched
            ? DB::table('post_excerpts')->whereIn('platform_post_id', $ids)->get()->keyBy('platform_post_id')
            : $rows;
    }

    /** Testo da mostrare per una riga (solo ready/empty), altrimenti null. */
    private function shown(\stdClass $row): ?string
    {
        if (!in_array($row->status, ['ready', 'empty'], true)) return null;
        return (string) $row->excerpt !== '' ? (string) $row->excerpt : null;
    }

    /** Fallito da più di FAILED_RETRY_MIN minuti, o lettura 'pending' abbandonata: si può ritentare. */
    private function isRetryable(\stdClass $row): bool
    {
        return $row->status === 'failed' || $row->status === 'pending'
            ? strtotime((string) $row->fetched_at) <= $this->staleBefore((string) $row->status)
            : false;
    }

    private function staleBefore(string $status): int
    {
        return time() - ($status === 'pending' ? self::PENDING_STALE : self::FAILED_RETRY_MIN * 60);
    }

    /**
     * Prenota la lettura di un post: solo chi ottiene la riga chiama Facebook. Post senza riga:
     * si inserisce una riga 'pending' (UNIQUE sul post, vince una sola richiesta). Riga 'failed'
     * scaduta o 'pending' abbandonata: UPDATE condizionato, deve cambiare esattamente 1 riga.
     * Chi perde la prenotazione esce subito, senza attese.
     */
    private function claim(int $pageId, string $postId, ?\stdClass $row): bool
    {
        try {
            $now = date('Y-m-d H:i:s');
            if ($row === null) {
                return DB::table('post_excerpts')->insertOrIgnore([
                    'page_id' => $pageId, 'platform_post_id' => $postId, 'excerpt' => null,
                    'status' => 'pending', 'fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]) === 1;
            }
            if (!$this->isRetryable($row)) return false;
            return DB::table('post_excerpts')
                ->where('id', $row->id)->where('status', $row->status)
                ->where('fetched_at', '<=', date('Y-m-d H:i:s', $this->staleBefore((string) $row->status)))
                ->update(['status' => 'pending', 'fetched_at' => $now, 'updated_at' => $now]) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function fetchAndStore(int $pageId, string $token, string $postId, float $timeout): ?string
    {
        $post = $this->meta->getPost($postId, $token, $timeout);
        $now  = date('Y-m-d H:i:s');
        if ($post === null) {
            $this->save($postId, null, 'failed', $now);
            return null;
        }
        [$excerpt, $status] = self::extract($post);
        $this->save($postId, $excerpt, $status, $now);
        return $excerpt;
    }

    /** Aggiorna la riga prenotata con claim(). */
    private function save(string $postId, ?string $excerpt, string $status, string $now): void
    {
        try {
            DB::table('post_excerpts')->where('platform_post_id', $postId)
                ->update(['excerpt' => $excerpt, 'status' => $status, 'fetched_at' => $now, 'updated_at' => $now]);
        } catch (\Throwable $e) {
            $this->logger?->info('Post excerpt: salvataggio non riuscito ' . $this->safe($e->getMessage()));
        }
    }

    /**
     * Testo da mostrare per un post letto da Facebook: message, altrimenti story, altrimenti
     * titolo/descrizione del link già presenti nella risposta; senza nulla → NO_TEXT.
     *
     * @param  array<string,mixed> $post
     * @return array{0:string,1:string} [estratto, stato ready|empty]
     */
    public static function extract(array $post): array
    {
        $text = self::clean((string) ($post['message'] ?? ''));
        if ($text === '') $text = self::clean((string) ($post['story'] ?? ''));
        if ($text === '') {
            foreach (($post['attachments']['data'] ?? []) as $a) {
                if (!is_array($a)) continue;
                $text = self::clean((string) ($a['title'] ?? ''));
                if ($text === '') $text = self::clean((string) ($a['description'] ?? ''));
                if ($text !== '') break;
            }
        }
        if ($text === '') return [self::NO_TEXT, 'empty'];
        if (mb_strlen($text) > self::MAX_CHARS) {
            $text = rtrim(mb_substr($text, 0, self::MAX_CHARS - 1)) . '…';
        }
        return [$text, 'ready'];
    }

    /** Testo semplice su una riga: niente HTML, controlli, spazi multipli o token. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text);
        $text = strip_tags($text);
        $text = preg_replace('/(access_token=)[^&\s"]+/i', '', $text) ?? $text;
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** Prime $words parole; "…" in fondo solo se ha tagliato. 0 parole = stringa vuota. */
    public static function truncateWords(string $text, int $words): string
    {
        $text = trim($text);
        if ($words <= 0 || $text === '') return '';
        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) <= $words) return implode(' ', $parts);
        return implode(' ', array_slice($parts, 0, $words)) . '…';
    }

    private function devMode(): bool
    {
        try {
            return (string) DB::table('app_settings')->where('key', 'dev_mode')->value('value') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private function safe(string $m): string
    {
        return preg_replace('/(access_token=)[^&\s"]+/i', '$1[REDACTED]', $m) ?? '';
    }
}
