<?php
// src/Services/ModerationService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Illuminate\Database\Capsule\Manager as DB;
use Monolog\Logger;

/**
 * Orchestrates the full moderation lifecycle:
 *   receive comment → enrich with Meta metadata → AI pipeline → persist → ban check → outcome
 */
class ModerationService
{
    /** Stati in cui un commento è nascosto al pubblico: una modifica richiede revisione umana. */
    private const HIDDEN_EDIT_STATUSES = ['hidden', 'hidden_reportable', 'escalated_reportable', 'reported_legal', 'appeal_pending'];

    /**
     * Emoji che possono essere un insulto, una minaccia o un'allusione offensiva: un commento che le
     * contiene va sempre all'AI, anche se è fatto di sole emoji.
     */
    private const FLAGGED_EMOJI = [
        "\u{1F595}", "\u{1F4A9}", "\u{1F437}", "\u{1F416}", "\u{1F43D}", "\u{1F921}", "\u{1F52B}", "\u{1F52A}",
        "\u{1F5E1}", "\u{1F4A3}", "\u{1F9E8}", "\u{1FA93}", "\u{2620}", "\u{1F480}", "\u{1F346}", "\u{1F351}",
        "\u{1F4A6}", "\u{1F92E}", "\u{1F400}", "\u{1F40D}", "\u{1F98D}", "\u{1F412}", "\u{1F435}", "\u{1F648}",
        "\u{1F649}", "\u{1F64A}", "\u{262D}", "\u{2721}",
    ];

    /**
     * Emoji dell'elenco "sempre all'AI" (per mostrarlo nelle Impostazioni).
     *
     * @return list<string>
     */
    public static function flaggedEmoji(): array
    {
        return self::FLAGGED_EMOJI;
    }

    /** Filtro emoji acceso nelle Impostazioni (predefinito: sì). */
    private function emojiFilterEnabled(): bool
    {
        try {
            return DB::table('app_settings')->where('key', 'emoji_filter_enabled')->value('value') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * True se il testo è vuoto o fatto solo di spazi e caratteri invisibili
     * (spazi, a capo, NBSP, zero-width, BOM): nessun contenuto da valutare.
     */
    public static function isBlankText(string $text): bool
    {
        $t = preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $text);
        return $t === '' || ($t === null && trim($text) === '');
    }

    /**
     * True se il testo è fatto soltanto di emoji innocue (con eventuali spazi e punteggiatura):
     * niente lettere né cifre e nessuna emoji dell'elenco FLAGGED_EMOJI. Non serve l'AI.
     */
    public static function isHarmlessEmojiOnly(string $text): bool
    {
        // Spazi, selettori di variante, giuntori e tonalità della pelle non contano.
        $t = preg_replace('/[\s\x{200B}-\x{200D}\x{2060}\x{FE0E}\x{FE0F}\x{1F3FB}-\x{1F3FF}]+/u', '', $text);
        if (!is_string($t) || $t === '') {
            return false;
        }
        $emoji = '\x{1F000}-\x{1FAFF}\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}'
               . '\x{00A9}\x{00AE}\x{203C}\x{2049}\x{2122}\x{2139}\x{20E3}\x{3030}\x{303D}\x{3297}\x{3299}';
        // Solo emoji e punteggiatura, con almeno un'emoji
        if (preg_match('/^[' . $emoji . '\p{P}]+$/u', $t) !== 1 || preg_match('/[' . $emoji . ']/u', $t) !== 1) {
            return false;
        }
        foreach (self::FLAGGED_EMOJI as $flagged) {
            if (str_contains($t, $flagged)) {
                return false;
            }
        }
        return true;
    }

    /** Letture dell'estratto del post già tentate da questa istanza (= richiesta HTTP del webhook). */
    private int $excerptPrefetches = 0;

    public function __construct(
        private readonly ClaudeService    $claude,
        private readonly BanService       $ban,
        private readonly MetaGraphService $meta,
        private readonly PostContextService $postContext,
        private readonly LicenseService   $license,
        private ?Logger                   $logger = null,
        private readonly ?PostExcerptService $postExcerpt = null,
    ) {}

    // ──────────────────────────────────────────────────────────────────
    // Dev mode helper
    // ──────────────────────────────────────────────────────────────────

    /**
     * Returns true when dev_mode is enabled in app_settings.
     * In dev mode the AI pipeline runs normally but no real actions
     * are executed: no Facebook deletes, no violation increments, no bans.
     * Comments get the normal status (hidden, approved...) plus is_dev = 1, shown with a DEV badge.
     */
    // ──────────────────────────────────────────────────────────────────
    // Ban notification helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * Effetti collaterali del ripristino di un commento (appello accolto,
     * unhide manuale, re-analisi dopo modifica): se il commento era stato contato
     * il contatore violazioni scala di 1 (minimo 0) e, se aveva fatto scattare un
     * ban ancora attivo, il ban viene revocato (vedi BanService).
     */
    private function applyRestoreSideEffects(int $commentId, int $socialUserId): void
    {
        if ($this->claimViolation($commentId, counted: false)) {
            $current = (int) (DB::table('social_users')->where('id', $socialUserId)->value('violation_count') ?? 0);
            DB::table('social_users')->where('id', $socialUserId)->update([
                'violation_count' => max(0, $current - 1),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
        }

        $revoked = $this->ban->revokeBanForRestoredComment($socialUserId, $commentId);
        if ($revoked) {
            $this->logger?->info("Ban revocato per ripristino commento #{$commentId} (utente {$socialUserId})");
        }
    }

    /**
     * Segna il commento come contato (o non più contato) nel contatore violazioni.
     * False se lo era già: lo stesso commento non conta né scala due volte.
     * Senza la migrazione 019 vale il comportamento precedente (sempre true).
     */
    private function claimViolation(int $commentId, bool $counted): bool
    {
        if (!DB::schema()->hasColumn('comments', 'violation_counted')) return true;
        return DB::table('comments')->where('id', $commentId)
            ->where('violation_counted', $counted ? 0 : 1)
            ->update(['violation_counted' => $counted ? 1 : 0]) === 1;
    }

    /**
     * Revisione manuale ("Nascondi e rispondi"): il nome visualizzato NON entra nel testo
     * (pseudonimizzazione). Rimuove il segnaposto {nome}, anche dai template personalizzati
     * ("Ciao {nome}, ..." → "Ciao, ..."). Gli avvisi AUTOMATICI continuano a usare il nome.
     */
    private function stripName(string $template): string
    {
        $out = (string) preg_replace('/[ \t]*@?\{nome\}/u', '', $template);
        return ltrim($out, " \t,;:");
    }

    /**
     * Avviso "ban imminente": inviato quando l'utente RAGGIUNGE la soglia di
     * violazioni (set-recid) — il commento è nascosto ma il ban non è ancora
     * scattato. Va in aggiunta alla notifica di rimozione (con appello).
     */
    private function postBanWarningReply(string $platformCommentId, string $displayName, string $pageToken): void
    {
        try {
            $default = "Ciao {nome}, ti informiamo che ulteriori violazioni comporteranno una sospensione temporanea dalla pagina.";
            $template = DB::table('app_settings')
                ->where('key', 'ban_warning_template')
                ->value('value') ?? $default;

            $message = str_replace('{nome}', $displayName ?: 'utente', $template);
            $this->meta->replyToComment($platformCommentId, $message, $pageToken);
        } catch (\Throwable $e) {
            $this->logger?->warning('[BanWarning] Could not post warning reply: ' . $e->getMessage());
        }
    }

    /**
     * Motivazione per i commenti auto-nascosti mentre l'utente è GIÀ sospeso.
     * Template dedicato (senza appello): il commento non è stato analizzato,
     * è nascosto come effetto del ban in corso.
     */
    private function postBannedUserHideReply(
        string  $platformCommentId,
        string  $displayName,
        string  $duration,
        ?string $expiresAt,
        string  $pageToken,
    ): void {
        try {
            $default = "Ciao {nome}, questo commento è stato nascosto perché il tuo account è attualmente sospeso dalla pagina. Potrai tornare a commentare il {scadenza}.";
            $template = DB::table('app_settings')
                ->where('key', 'banned_user_hide_template')
                ->value('value') ?? $default;

            $expiresFormatted = $expiresAt
                ? (new \DateTime($expiresAt))->format('d/m/Y \a\l\l\e H:i')
                : 'data da definire';

            $message = str_replace(
                ['{nome}', '{durata}', '{scadenza}'],
                [$displayName ?: 'utente', $duration, $expiresFormatted],
                $template,
            );

            $this->meta->replyToComment($platformCommentId, $message, $pageToken);
        } catch (\Throwable $e) {
            $this->logger?->warning('[BannedUserHide] Could not post reply: ' . $e->getMessage());
        }
    }

    /**
     * Posta una risposta di notifica ban attivo sul commento rimosso.
     * Chiamato quando scatta il ban (in aggiunta alla notifica di rimozione).
     */
    private function postBanNotificationReply(
        string  $platformCommentId,
        string  $displayName,
        string  $duration,
        ?string $expiresAt,
        string  $pageToken,
    ): void {
        try {
            $default = "Ciao {nome}, il tuo commento è stato rimosso e il tuo account è stato temporaneamente sospeso dalla pagina per {durata}.\n\n"
                     . "Potrai tornare a commentare il {scadenza}.";

            $template = DB::table('app_settings')
                ->where('key', 'ban_notification_template')
                ->value('value') ?? $default;

            $expiresFormatted = $expiresAt
                ? (new \DateTime($expiresAt))->format('d/m/Y \a\l\l\e H:i')
                : 'data da definire';

            $message = str_replace(
                ['{nome}', '{durata}', '{scadenza}'],
                [$displayName ?: 'utente', $duration, $expiresFormatted],
                $template,
            );

            $this->meta->replyToComment($platformCommentId, $message, $pageToken);
        } catch (\Throwable $e) {
            $this->logger?->warning('[BanNotification] Could not post ban reply: ' . $e->getMessage());
        }
    }

    /**
     * Formatta la durata del ban in italiano leggibile.
     * Es: "1 ora", "7 giorni", "30 giorni"
     *
     * @param array<string,mixed> $cfg
     */
    private function formatBanDuration(int $banLevel, array $cfg): string
    {
        if ($banLevel <= 1) {
            $hours = $cfg['hours_1'];
            return $hours === 1 ? '1 ora' : "{$hours} ore";
        }
        if ($banLevel === 2) {
            $days = $cfg['days_2'];
            return $days === 1 ? '1 giorno' : "{$days} giorni";
        }
        $days = $cfg['days_3'];
        return $days === 1 ? '1 giorno' : "{$days} giorni";
    }

    private function isDevMode(): bool
    {
        try {
            $val = DB::table('app_settings')->where('key', 'dev_mode')->value('value');
            return (bool)(int)($val ?? '0');
        } catch (\Throwable) {
            return false;
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Entry point: process a raw comment from a webhook
    // ──────────────────────────────────────────────────────────────────

    private const EDIT_RECHECK_DELAY = 300;

    /** La rianalisi non slitta oltre questo multiplo dell'attesa, contato dalla prima modifica. */
    private const EDIT_RECHECK_MAX_FACTOR = 3;

    private const AUTO_RESTORE_NOTE = 'Testo modificato accettato dalla rianalisi automatica';

    /**
     * Ogni rivalutazione aggiunge una riga di log: l'esito (decisione umana o rianalisi) finisce
     * sull'ultima, e le righe di escalation precedenti restavano `pending_human` per sempre,
     * falsando le statistiche della revisione umana. Qui si chiudono con lo stesso esito.
     */
    private function closeOpenEscalations(int $commentId, int $exceptLogId, string $finalAction): void
    {
        if (!in_array($finalAction, ['approved', 'hidden'], true)) return;
        DB::table('moderation_log')
            ->where('comment_id', $commentId)
            ->where('id', '<>', $exceptLogId)
            ->where('final_action', 'pending_human')
            ->update(['final_action' => $finalAction]);
    }

    /** La colonna `message_tags` esiste solo dopo la migrazione 024: senza, nessun tag viene salvato. */
    private function hasTagsColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = DB::schema()->hasColumn('comments', 'message_tags');
            } catch (\Throwable) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * Utenti taggati nel commento, letti da Facebook (il webhook non li porta). Serve a sostituire
     * i loro nomi con un segnaposto prima di inviare il testo all'AI. Se la lettura fallisce
     * si ritorna null e il chiamante usa il testo originale: la moderazione non si ferma.
     *
     * @return list<array{id:string,name:string,offset:int,length:int}>|null
     */
    private function fetchTags(string $platformCommentId, string $pageToken, string $text): ?array
    {
        if ($platformCommentId === '' || $pageToken === '' || trim($text) === '') return [];
        $tags = $this->meta->getCommentTags($platformCommentId, $pageToken);
        if ($tags === null) {
            $this->logger?->warning("Commento {$platformCommentId}: tag non letti da Facebook, all'AI va il testo originale");
        }
        return $tags;
    }

    /** La colonna `parent_platform_id` esiste solo dopo la migrazione 013: senza, si salva come prima. */
    private function hasParentColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = DB::schema()->hasColumn('comments', 'parent_platform_id');
            } catch (\Throwable) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * Impostazioni della rianalisi dopo modifica (feature Pro `edit_recheck`).
     * Senza licenza la funzione è spenta: la modifica viene solo registrata.
     *
     * @return array{enabled:bool, delay:int, approved:bool, queue:bool, action:string}
     */
    private function editRecheckConfig(): array
    {
        $cfg = ['enabled' => false, 'delay' => 5, 'approved' => true, 'queue' => true, 'action' => 'hide'];
        if (!$this->license->hasFeature('edit_recheck')) {
            return $cfg;
        }
        try {
            $rows = DB::table('app_settings')->where('key', 'like', 'edit_recheck_%')->pluck('value', 'key')->toArray();
        } catch (\Throwable) {
            $rows = [];
        }
        $cfg['enabled']  = (bool) (int) ($rows['edit_recheck_enabled']  ?? 1);
        $cfg['delay']    = max(1, min(60, (int) ($rows['edit_recheck_delay_min'] ?? 5)));
        $cfg['approved'] = (bool) (int) ($rows['edit_recheck_approved'] ?? 1);
        $cfg['queue']    = (bool) (int) ($rows['edit_recheck_queue']    ?? 1);
        $cfg['action']   = ($rows['edit_recheck_action'] ?? 'hide') === 'queue' ? 'queue' : 'hide';
        return $cfg;
    }

    /**
     * @param array<string,mixed> $page
     * @param array<string,mixed> $webhookComment
     * @return array<string,mixed>
     */
    public function processWebhookComment(array $webhookComment, array $page): array
    {
        $result = $this->processWebhookCommentCore($webhookComment, $page);
        $this->prefetchPostExcerpt($webhookComment, $page, $result);
        return $result;
    }

    /**
     * Inizio del testo del post per la coda di revisione: best effort, DOPO la moderazione
     * (che non aspetta Facebook per questo), solo per i commenti che finiscono davanti a un
     * moderatore. Mai eccezioni, mai chiamate in dev mode (le fa il servizio).
     *
     * @param array<string,mixed> $webhookComment
     * @param array<string,mixed> $page
     * @param array<string,mixed> $result
     */
    private function prefetchPostExcerpt(array $webhookComment, array $page, array $result): void
    {
        if ($this->postExcerpt === null || ($webhookComment['verb'] ?? 'add') === 'edited') return;
        // Al massimo una lettura per richiesta HTTP del webhook (la risposta 200 è sincrona):
        // gli altri commenti dello stesso lotto li recupera il riempimento pigro della coda.
        if ($this->excerptPrefetches >= 1) return;
        if (!in_array($result['action'] ?? '', ['escalated_human', 'escalated_reportable', 'fact_check_queued_human', 'whataboutism_queued_human'], true)) return;
        $this->excerptPrefetches++;
        try {
            $this->postExcerpt->forPost($page, (string) ($webhookComment['post_id'] ?? ''));
        } catch (\Throwable) {
            // la moderazione è già conclusa
        }
    }

    /**
     * @param array<string,mixed> $page
     * @param array<string,mixed> $webhookComment
     * @return array<string,mixed>
     */
    private function processWebhookCommentCore(array $webhookComment, array $page): array
    {
        $verb = $webhookComment['verb'] ?? 'add';

        // ── Handle edited comments separately ────────────────────────
        if ($verb === 'edited') {
            return $this->processEditedComment($webhookComment, $page);
        }

        // 1. Resolve commenter identity BEFORE upserting.
        //    Meta's feed webhook often omits `from` for regular users (privacy / PPCA
        //    gating), which previously caused every comment to collapse onto the same
        //    social_user row (platform_user_id=''). The page token is always allowed
        //    to read `from.{id,name}` on comments belonging to its own page via the
        //    comment endpoint — so we fall back to that whenever either field is
        //    missing from the webhook payload.
        $fromId   = $webhookComment['from']['id']   ?? '';
        $fromName = $webhookComment['from']['name'] ?? '';

        if (empty($fromId) || empty($fromName)) {
            $commentData = $this->meta->getComment(
                $webhookComment['id'],
                $page['page_access_token']
            );
            $fromId   = $fromId   ?: ($commentData['from']['id']   ?? '');
            $fromName = $fromName ?: ($commentData['from']['name'] ?? '');
        }

        // Last-resort: if Meta refuses to disclose identity at all, we still persist
        // the comment but under a stable synthetic id derived from the platform
        // comment id, so different commenters don't collide on a single row.
        $identityResolved = !empty($fromId);
        if (!$identityResolved) {
            $this->logger?->warning(
                "Webhook comment {$webhookComment['id']}: Meta did not disclose 'from' — " .
                "check pages_read_engagement / pages_manage_metadata on the page token"
            );
            $fromId = 'unknown_' . hash('sha256', (string) $webhookComment['id']);
        }

        // 2. Upsert the social user with the resolved identity
        $socialUser = $this->upsertSocialUser(
            platformUserId: $fromId,
            displayName:    $fromName ?: null,
            platform:       'facebook',
        );

        // 3. Check if user is already banned → auto-remove without calling AI
        if ($this->ban->isUserBanned($socialUser['id'])) {
            $platformCommentId = $webhookComment['id'];

            // Motivazione auto-nascondimento durante la sospensione (template dedicato, senza appello)
            if (!$this->isDevMode() && !empty($page['page_access_token'])) {
                $banStatus = $this->ban->getUserBanStatus($socialUser['id']);
                $cfg       = $this->ban->getConfig();
                $banLevel  = $this->ban->countUserBans($socialUser['id']);
                $duration  = $this->formatBanDuration($banLevel, $cfg);

                $this->postBannedUserHideReply(
                    platformCommentId: $platformCommentId,
                    displayName:       $socialUser['display_name'] ?? '',
                    duration:          $duration,
                    expiresAt:         $banStatus['expires_at'] ?? null,
                    pageToken:         $page['page_access_token'],
                );
            }

            if (!$this->isDevMode()) {
                $this->meta->hideComment($platformCommentId, $page['page_access_token']);
            } else {
                $this->logger?->info("[DEV MODE] Skipped auto-hide for banned user {$socialUser['id']}");
            }
            return ['action' => 'auto_hidden_banned_user', 'user_id' => $socialUser['id'], 'dev_mode' => $this->isDevMode()];
        }

        // 4. Look up an identical prior comment from the SAME user.
        //    We must NOT silently skip duplicates: a re-post of a comment that was
        //    previously hidden would otherwise stay publicly visible (moderation
        //    bypass). Instead we re-apply the known verdict WITHOUT calling the AI
        //    again. Only when the prior copy has no final decision yet do we moderate
        //    the new copy normally.
        $commentHash = hash('sha256', $webhookComment['message'] ?? '');
        $prior = $this->priorWithSameText((int) $socialUser['id'], $commentHash);

        $hiddenStatuses = ['hidden', 'hidden_reportable', 'removed', 'reported_legal'];
        $cachedVerdict  = null; // 'hide' | 'approve' | null (→ moderate normally)
        if ($prior) {
            if (in_array($prior->status, $hiddenStatuses, true)) $cachedVerdict = 'hide';
            elseif ($prior->status === 'approved')               $cachedVerdict = 'approve';
        }

        // 4b. Utenti taggati: i loro nomi non vanno all'AI (segnaposto), il testo salvato resta intatto.
        $tags = $this->fetchTags((string) $webhookComment['id'], (string) ($page['page_access_token'] ?? ''), (string) ($webhookComment['message'] ?? ''));

        // 5. Persist the new comment (it IS a distinct comment on Facebook)
        $row = [
            'platform'            => 'facebook',
            'platform_comment_id' => $webhookComment['id'],
            'platform_post_id'    => $webhookComment['post_id'] ?? '',
            'page_id'             => $page['id'],
            'social_user_id'      => $socialUser['id'],
            'content'             => $webhookComment['message'] ?? '',
            'content_hash'        => $commentHash,
            'status'              => 'pending',
            'is_dev'              => $this->isDevMode() ? 1 : 0,
            'received_at'         => date('Y-m-d H:i:s'),
        ];
        if (!empty($webhookComment['parent_id']) && $this->hasParentColumn()) {
            $row['parent_platform_id'] = (string) $webhookComment['parent_id'];
        }
        if ($tags && $this->hasTagsColumn()) {
            $row['message_tags'] = TagMasker::encode($tags);
        }
        $commentId = DB::table('comments')->insertGetId($row);

        // 5b. Re-apply a known verdict for identical re-posts, without the AI.
        if ($cachedVerdict === 'approve') {
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => 'approved',
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            return ['action' => 'duplicate_approved', 'comment_id' => $commentId];
        }
        if ($cachedVerdict === 'hide') {
            $activePolicyId = DB::table('policies')->where('is_active', 1)->value('id') ?? 1;
            $priorLog       = DB::table('moderation_log')->where('comment_id', $prior->id)
                ->whereRaw("COALESCE(final_action, '') <> 'comment_edited'")->orderByDesc('id')->first();
            $reportable     = in_array($prior->status, ['hidden_reportable', 'reported_legal'], true);

            $result = new ModerationResult(
                stage:        'system',
                decision:     $reportable ? 'reportable' : 'hide',
                confidence:   1.0,
                reason:       $priorLog->ai_reason        ?? 'Ripetizione di un commento già moderato',
                publicReason: $priorLog->ai_public_reason ?? null,
                categories:   json_decode($priorLog->ai_categories ?? '[]', true) ?: [],
                severity:     $priorLog->ai_severity      ?? null,
                model:        'cache:duplicate',
            );
            $logId = DB::table('moderation_log')->insertGetId([
                'comment_id'       => $commentId,
                'stage'            => 'system',
                'policy_id'        => $priorLog->policy_id ?? $activePolicyId,
                'ai_decision'      => $result->decision,
                'ai_confidence'    => 1.0,
                'ai_reason'        => $result->reason,
                'ai_public_reason' => $result->publicReason,
                'ai_categories'    => json_encode($result->categories),
                'ai_severity'      => $result->severity,
                'ai_model'         => 'cache:duplicate',
                'final_action'     => 'hidden',
                'created_at'       => date('Y-m-d H:i:s'),
            ]);
            return $this->executeHide(
                $commentId, $socialUser, $page, $result, $logId,
                decidedBy: 'ai', reportable: $reportable,
            );
        }

        // 5c. Testo vuoto (o solo spazi) e solo emoji innocue: si approva senza chiamare l'AI
        //     (nessun costo, nessuna coda). Stesso interruttore "Filtri prima dell'AI".
        $rawMessage = (string) ($webhookComment['message'] ?? '');
        $blank      = $this->emojiFilterEnabled() && self::isBlankText($rawMessage);
        if ($this->emojiFilterEnabled() && ($blank || self::isHarmlessEmojiOnly($rawMessage))) {
            $now = date('Y-m-d H:i:s');
            DB::table('comments')->where('id', $commentId)->update(['status' => 'approved', 'processed_at' => $now]);
            DB::table('moderation_log')->insert([
                'comment_id'   => $commentId,
                'stage'        => 'system',
                'policy_id'    => DB::table('policies')->where('is_active', 1)->value('id') ?? 1,
                'ai_decision'  => 'allow',
                'ai_model'     => $blank ? 'rule:empty' : 'rule:emoji-only',
                'human_note'   => $blank ? 'Commento senza testo: approvato senza valutazione AI'
                                         : 'Solo emoji: approvato senza valutazione AI',
                'final_action' => 'approved',
                'created_at'   => $now,
            ]);
            return ['action' => $blank ? 'empty_approved' : 'emoji_only_approved', 'comment_id' => $commentId];
        }

        // 6. Load active policy
        $policy = DB::table('policies')->where('is_active', 1)->first();
        if (!$policy) {
            $this->logger?->error('No active moderation policy found.');
            return ['action' => 'error_no_policy', 'comment_id' => $commentId];
        }

        // 7. Enrich with Meta account metadata (best-effort, non-blocking).
        //    Skip when we only have a synthetic id — Graph would 400 on it anyway.
        $accountMeta = $identityResolved
            ? $this->fetchAccountMeta($fromId, $page['page_access_token'])
            : [];

        // 8. Build enriched context for Claude (+ riassunto del post, feature Pro `post_context`)
        $commentContext = $this->buildCommentContext(
            TagMasker::mask((string) ($webhookComment['message'] ?? ''), $tags),
            $socialUser,
            $accountMeta,
            $this->postContext->forPost($page, (string) ($webhookComment['post_id'] ?? '')),
        );

        // 9. Run AI moderation pipeline
        // Read reason_max_words from app_settings (default 40)
        $reasonMaxWords = 40;
        try {
            $rmw = DB::table('app_settings')->where('key', 'reason_max_words')->value('value');
            if ($rmw !== null) $reasonMaxWords = max(10, (int) $rmw);
        } catch (\Throwable) {}

        // Operator-editable moderation rules (the technical block is appended in ClaudeService).
        $moderationPrompt = $policy->moderation_prompt;

        // Per-page AI threshold overrides (Pro). null = use global.
        [$pgHaiku, $pgSonnet] = $this->pageThresholdOverrides((int) ($page['id'] ?? 0));
        $aiFeatures = $this->effectiveAiFeatures((int) ($page['id'] ?? 0));

        $result = $this->claude->moderate(
            commentText:         $commentContext,
            moderationPrompt:    $moderationPrompt,
            reasonMaxWords:      $reasonMaxWords,
            haikuThreshold:      $pgHaiku,
            sonnetThreshold:     $pgSonnet,
            factCheckEnabled:    $aiFeatures['fact_check'],
            whataboutismEnabled: $aiFeatures['whataboutism'],
            editorialEnabled:    $aiFeatures['editorial'],
        );

        // 10. Persist moderation log
        $logId = DB::table('moderation_log')->insertGetId([
            'comment_id'              => $commentId,
            'stage'                   => $result->stage,
            'policy_id'               => $policy->id,
            'ai_decision'             => $result->decision,
            'ai_confidence'           => $result->confidence,
            'ai_reason'               => $result->reason,
            'ai_public_reason'        => $result->publicReason,
            'ai_categories'           => json_encode($result->categories),
            'ai_severity'             => $result->severity,
            'ai_model'                => $result->model,
            'ai_latency_ms'           => $result->latencyMs,
            'ai_fact_check_draft'       => $result->factCheckDraft,
            'ai_fact_check_sources'     => json_encode($result->factCheckSources),
            'ai_fact_check_confidence'  => $result->factCheckConfidence > 0.0 ? $result->factCheckConfidence : null,
            'ai_fact_check_latency_ms'  => $result->factCheckLatencyMs > 0    ? $result->factCheckLatencyMs  : null,
            'ai_editorial_category'     => $result->editorialCategory,
            'ai_fact_check_suggested'   => $result->factCheckSuggested ? 1 : 0,
            'ai_whataboutism_suggested' => $result->whataboutismSuggested ? 1 : 0,
            'ai_whataboutism_draft'     => $result->whataboutismDraft,
            'ai_whataboutism_confidence'=> $result->whataboutismConfidence > 0.0 ? $result->whataboutismConfidence : null,
            'ai_whataboutism_latency_ms'=> $result->whataboutismLatencyMs > 0    ? $result->whataboutismLatencyMs  : null,
            'final_action'           => match(true) {
                $result->stage === 'human'                                         => 'pending_human',
                in_array($result->decision, ['hide','reportable'], true)           => 'hidden',
                default                                                            => 'approved',
            },
            'created_at'             => date('Y-m-d H:i:s'),
        ]);

        // 11. Act on AI decision
        return match (true) {
            $result->stage === 'human'         => $this->escalateToHuman($commentId, $result, logId: $logId),
            // Illegal / reportable content is NEVER deleted: it is hidden, the author
            // is notified, and it lands in the Segnalazioni queue for legal handling.
            $result->decision === 'reportable' => $this->escalateToHuman($commentId, $result, reportable: true, logId: $logId),
            $result->decision === 'hide'       => $this->executeHide(
                $commentId, $socialUser, $page, $result, $logId, decidedBy: 'ai'
            ),
            default                            => $this->approveComment($commentId, $result, $page, $socialUser, $logId),
        };
    }

    // ──────────────────────────────────────────────────────────────────
    // Human decision (called from the admin panel)
    // ──────────────────────────────────────────────────────────────────

    /**
     * @return array<string,mixed>
     */
    public function applyHumanDecision(
        int    $commentId,
        string $decision,
        int    $adminUserId,
        string $note   = '',
        bool   $silent = false,
        ?string $replyText = null,
    ): array {
        $comment    = DB::table('comments')->find($commentId);
        if (!$comment) return ['error' => 'Comment not found'];

        $page       = DB::table('connected_pages')->find($comment->page_id);
        $socialUser = DB::table('social_users')->find($comment->social_user_id);
        // La riga "commento modificato" non è una valutazione: la decisione va su quella prima.
        $log        = DB::table('moderation_log')
            ->where('comment_id', $commentId)
            ->whereRaw("COALESCE(final_action, '') <> 'comment_edited'")
            ->orderByDesc('id')
            ->first();

        // Guard: if no log exists yet (e.g. manual test record), create a minimal one
        if (!$log) {
            $activePolicy = DB::table('policies')->where('is_active', 1)->value('id') ?? 1;
            $logId = DB::table('moderation_log')->insertGetId([
                'comment_id'   => $commentId,
                'stage'        => 'human',
                'policy_id'    => $activePolicy,
                'ai_decision'  => null,
                'final_action' => 'pending_human',
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
            $log = DB::table('moderation_log')->find($logId);
            if (!$log) {
                throw new \RuntimeException("Registro di moderazione non creato per il commento {$commentId}");
            }
        }

        DB::table('moderation_log')->where('id', $log->id)->update([
            'human_user_id'    => $adminUserId,
            'human_decision'   => $decision,
            'human_note'       => $note,
            'human_decided_at' => date('Y-m-d H:i:s'),
            'final_action'     => match($decision) {
                'hide'    => 'hidden',
                'unhide'  => 'approved',
                default   => 'approved',
            },
        ]);

        $this->closeOpenEscalations($commentId, (int) $log->id, in_array($decision, ['hide', 'keep_hidden'], true) ? 'hidden' : 'approved');

        // La protezione di una segnalazione la toglie solo un moderatore che dichiara il contenuto lecito.
        if (in_array($decision, ['allow', 'unhide'], true)) {
            RetentionService::releaseReport($commentId);
            self::clearModified($commentId, forgetOriginal: true);
        } else {
            RetentionService::holdIfReportable($commentId);
        }

        if ($decision === 'hide') {
            $result = new ModerationResult(
                stage: 'human', decision: 'hide', confidence: 1.0,
                reason: $note, categories: [], model: 'human',
            );
            return $this->executeHide(
                $commentId, (array) $socialUser, (array) $page,
                $result, $log->id, decidedBy: 'human', adminUserId: $adminUserId,
                silent: $silent, replyText: $replyText,
            );
        }

        // keep_hidden: commento già nascosto da AI (escalated_reportable),
        // confermato dal moderatore — non rieseguire hide su FB, non incrementare violations
        if ($decision === 'keep_hidden') {
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => 'hidden_reportable',
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            DB::table('moderation_log')->where('id', $log->id)->update([
                'final_action' => 'hidden',
            ]);
            return ['action' => 'kept_hidden', 'comment_id' => $commentId];
        }

        if ($decision === 'unhide') {
            $platformId = $comment->platform_comment_id ?? '';
            if ($platformId && $page) {
                $this->meta->unhideComment($platformId, $page->page_access_token);
            }
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => 'approved',
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            // Ripristino: contatore -1 e revoca eventuale ban innescato da questo commento
            $this->applyRestoreSideEffects($commentId, (int) $comment->social_user_id);
            // Log appeal accepted
            DB::table('moderation_log')->insertGetId([
                'comment_id'       => $commentId,
                'stage'            => 'human',
                'policy_id'        => $log->policy_id ?? 1,
                'human_user_id'    => $adminUserId,
                'human_decision'   => 'unhide',
                'human_note'       => $note ?: 'Appeal accepted — comment restored',
                'human_decided_at' => date('Y-m-d H:i:s'),
                'final_action'     => 'approved',
                'created_at'       => date('Y-m-d H:i:s'),
            ]);
            return ['action' => 'unhidden_appeal_accepted', 'comment_id' => $commentId];
        }

        DB::table('comments')->where('id', $commentId)->update([
            'status'       => 'approved',
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
        return ['action' => 'approved_by_human', 'comment_id' => $commentId];
    }

    // ──────────────────────────────────────────────────────────────────
    // Meta account metadata enrichment
    // ──────────────────────────────────────────────────────────────────

    /**
     * Fetch public profile metadata from Graph API.
     * Returns an array with account_age_days, fan_count, verified, etc.
     * Never throws — returns empty array on failure.
     *
     * @return array<string,mixed>
     */
    private function fetchAccountMeta(string $platformUserId, string $pageToken): array
    {
        try {
            $data = $this->meta->getUserPublicProfile($platformUserId, $pageToken);
            if (empty($data)) return [];

            $createdTime = $data['created_time'] ?? null;
            $ageDays = $createdTime
                ? (int) round((time() - strtotime($createdTime)) / 86400)
                : null;

            return [
                'name'             => $data['name'] ?? null,   // display name from Graph API
                'account_age_days' => $ageDays,
                'fan_count'        => $data['fan_count'] ?? null,
                'verified'         => $data['verified'] ?? false,
                'profile_url'      => $data['link'] ?? null,
            ];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Build an enriched text context for Claude.
     *
     * PRIVACY - no personal data is sent to the Anthropic API:
     *   - The real platform_user_id and display_name are NEVER included.
     *   - The commenter is identified only by a short, session-scoped pseudonym
     *     (e.g. "User-a3f9c2") derived via HMAC keyed on APP_SECRET,
     *     so it cannot be reversed by Anthropic.
     *   - account_age_days and fan_count are bucketed into labels,
     *     not transmitted as raw numbers.
     *   - profile_url is never transmitted.
     *   - The comment text itself may contain personal data typed by the user
     *     - that is inherent to content moderation and unavoidable.
     *
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $socialUser
     */
    private function buildCommentContext(string $message, array $socialUser, array $meta, ?string $postContext = null): string
    {
        $pseudonym = $this->pseudonymizeUserId((string) ($socialUser['platform_user_id'] ?? ''));

        $lines   = [];
        if ($postContext !== null && $postContext !== '') {
            $lines[] = "POST CONTEXT (summary of the page post this comment was written under - background only, do not moderate the post itself):";
            $lines[] = $postContext;
            $lines[] = "";
        }
        $lines[] = "COMMENT TO EVALUATE:";
        $lines[] = "\"{$message}\"";
        if (preg_match(TagMasker::PLACEHOLDER_PATTERN, $message)) {
            $lines[] = "NOTE: each [" . TagMasker::PLACEHOLDER . "_N] is a real person tagged in the comment (and notified by Facebook); "
                     . "the name is hidden for privacy and the same N is the same person. Treat it as an identifiable "
                     . "private person: the rules on insults, insinuations and defamation of identifiable persons apply as if the name were written.";
        }
        $lines[] = "";
        $lines[] = "USER CONTEXT (internal signal only - do not disclose to public):";
        $lines[] = "- User reference: {$pseudonym}";
        $lines[] = "- Violations on record: " . ($socialUser['violation_count'] ?? 0);
        $lines[] = "- Current ban status: " . ($socialUser['ban_status'] ?? 'clean');

        if (!empty($meta)) {
            if (isset($meta['account_age_days'])) {
                $age      = (int) $meta['account_age_days'];
                $ageLabel = match (true) {
                    $age < 30  => 'very new - higher scam risk',
                    $age < 180 => 'recent (under 6 months)',
                    $age < 730 => 'established (6 months to 2 years)',
                    default    => 'long-standing (over 2 years)',
                };
                $lines[] = "- Account age: {$ageLabel}";
            }
            if (isset($meta['fan_count'])) {
                $fans      = (int) $meta['fan_count'];
                $fansLabel = match (true) {
                    $fans === 0  => 'none',
                    $fans < 100  => 'very few (under 100)',
                    $fans < 1000 => 'moderate (100 to 999)',
                    default      => 'large (1000+)',
                };
                $lines[] = "- Followers/fans: {$fansLabel}";
            }
            if (isset($meta['verified'])) {
                $lines[] = "- Account verified: " . ($meta['verified'] ? 'yes' : 'no');
            }
        }

        $lines[] = "";
        $lines[] = $postContext
            ? "Evaluate only the comment text. Use the post context to judge relevance, irony and what the comment is replying to; user context is a supplementary risk signal."
            : "Evaluate only the comment text. User context is a supplementary risk signal.";

        return implode("\n", $lines);
    }

    /**
     * Derives a short, irreversible pseudonym for a platform user ID.
     *
     * Uses HMAC-SHA256 keyed on APP_SECRET so:
     *   - The mapping is deterministic within this installation (same user = same token).
     *   - It cannot be reversed by any third party (including Anthropic) without the key.
     *   - Different installations produce different pseudonyms for the same real user.
     *
     * Output example: "User-a3f9c2" (6 hex chars = 16 million values, safe for
     * the comment volumes expected in social moderation).
     */
    private function pseudonymizeUserId(string $platformUserId): string
    {
        $hash = hash_hmac('sha256', $platformUserId, $this->requireAppSecret());
        return 'User-' . substr($hash, 0, 6);
    }

    /**
     * Returns APP_SECRET or throws. Never falls back to a constant: a known
     * fallback secret would make appeal tokens and pseudonyms forgeable by
     * anyone who has read the (open-source) code.
     */
    private function requireAppSecret(): string
    {
        $secret = (string) ($_ENV['APP_SECRET'] ?? '');
        if ($secret === '') {
            throw new \RuntimeException('APP_SECRET is not configured');
        }
        return $secret;
    }

    // ──────────────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * @return array<string,mixed>
     */
    private function upsertSocialUser(string $platformUserId, ?string $displayName, string $platform): array
    {
        $user = DB::table('social_users')
            ->where('platform', $platform)
            ->where('platform_user_id', $platformUserId)
            ->first();

        if ($user) {
            // Update display_name if we now have a value and the stored one is empty
            if (!empty($displayName) && empty($user->display_name)) {
                DB::table('social_users')->where('id', $user->id)->update([
                    'display_name' => $displayName,
                    'updated_at'   => date('Y-m-d H:i:s'),
                ]);
                $user->display_name = $displayName;
            }
            return (array) $user;
        }

        $id = DB::table('social_users')->insertGetId([
            'platform'         => $platform,
            'platform_user_id' => $platformUserId,
            'display_name'     => $displayName,
            'ban_status'       => 'clean',
            'violation_count'  => 0,
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        return (array) DB::table('social_users')->find($id);
    }

    /**
     * Per-page AI threshold overrides (Pro feature `per_page_thresholds`).
     * Returns [haiku, sonnet, factCheckEnabled, whataboutismEnabled, editorialEnabled]; each value is
     * null when not set for the page, so the global settings apply.
     *
     * @return array{0: ?float, 1: ?float, 2: ?bool, 3: ?bool, 4: ?bool}
     */
    public function pageThresholdOverrides(int $pageId): array
    {
        try {
            $ps = DB::table('page_settings')->where('page_id', $pageId)->first();
        } catch (\Throwable) {
            return [null, null, null, null, null]; // table not migrated yet
        }
        if (!$ps) return [null, null, null, null, null];

        // isset(): una colonna non ancora migrata (es. 021) semplicemente non c'è → null.
        return [
            $ps->haiku_confidence_threshold  !== null ? (float) $ps->haiku_confidence_threshold  : null,
            $ps->sonnet_confidence_threshold !== null ? (float) $ps->sonnet_confidence_threshold : null,
            isset($ps->fact_check_enabled)       ? (bool) $ps->fact_check_enabled       : null,
            isset($ps->whataboutism_enabled)     ? (bool) $ps->whataboutism_enabled     : null,
            isset($ps->editorial_review_enabled) ? (bool) $ps->editorial_review_enabled : null,
        ];
    }

    /**
     * Interruttore globale (app_settings) di una funzione AI: acceso se manca o non è leggibile.
     */
    private function globalSwitch(string $key): bool
    {
        try {
            $v = DB::table('app_settings')->where('key', $key)->value('value');
        } catch (\Throwable) {
            return true;
        }
        return $v === null ? true : (bool) (int) $v;
    }

    /**
     * UNICO punto in cui si decide quali funzioni AI sono attive per una pagina.
     * Una funzione è attiva solo se lo sono: licenza (dove prevista), interruttore globale
     * e interruttore della pagina. La critica editoriale non ha licenza dedicata.
     *
     * @return array{fact_check: bool, whataboutism: bool, editorial: bool}
     */
    public function effectiveAiFeatures(int $pageId): array
    {
        [, , $pgFactCheck, $pgWhatabout, $pgEditorial] = $this->pageThresholdOverrides($pageId);

        return [
            'fact_check'   => $this->license->hasFeature('fact_check')
                && $this->globalSwitch('fact_check_enabled')   && ($pgFactCheck ?? true),
            'whataboutism' => $this->license->hasFeature('whataboutism')
                && $this->globalSwitch('whataboutism_enabled') && ($pgWhatabout ?? true),
            'editorial'    => $this->globalSwitch('editorial_review_enabled') && ($pgEditorial ?? true),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function escalateToHuman(int $commentId, ModerationResult $result, bool $reportable = false, int $logId = 0): array
    {
        $status = $reportable ? 'escalated_reportable' : 'escalated_human';

        if ($reportable) {
            // Potentially illegal content: NEVER deleted. Hide it from the public and
            // notify the author, then leave it in the Segnalazioni queue for a human
            // to assess legal action.
            $this->hideAndNotifyReportable($commentId, $result, $logId);
            $this->logger?->warning("Comment #{$commentId} flagged as REPORTABLE — hidden + queued for legal review");
        } else {
            $this->logger?->info("Comment #{$commentId} escalated to human review");
        }

        DB::table('comments')->where('id', $commentId)->update(['status' => $status]);
        PushService::notifyLater($reportable ? 'reportable' : 'queue', (string) DB::table('comments')->where('id', $commentId)->value('content'));

        return [
            'action'     => $reportable ? 'escalated_reportable' : 'escalated_human',
            'comment_id' => $commentId,
            'stage'      => $result->stage,
        ];
    }

    /**
     * Reportable (potentially illegal) content is never deleted. Hide it from the
     * public timeline and notify the author with the reason + appeal link — exactly
     * like a hide — but the comment keeps the 'escalated_reportable' status so it
     * stays in the Segnalazioni queue for a human to assess legal action.
     */
    private function hideAndNotifyReportable(int $commentId, ModerationResult $result, int $logId = 0): void
    {
        if ($this->isDevMode()) {
            $this->logger?->info("[DEV MODE] Would hide+notify reportable comment #{$commentId}");
            return;
        }

        $comment = DB::table('comments')->find($commentId);
        if (!$comment) return;
        $page    = DB::table('connected_pages')->find($comment->page_id);
        if (!$page) return;
        $socialUser = DB::table('social_users')->find($comment->social_user_id);

        $platformId  = $comment->platform_comment_id ?? '';
        $displayName = $socialUser->display_name ?? 'utente';

        // Notify the author (reportable template + appeal link) while the comment exists.
        $appealToken = $this->generateAppealToken($commentId, (int) $comment->social_user_id);
        $this->postHideReply(
            platformCommentId: $platformId,
            displayName:       $displayName,
            publicReason:      $result->publicReason ?? $result->reason ?? '',
            appealToken:       $appealToken,
            pageToken:         $page->page_access_token,
            reportable:        true,
            logId:             $logId,
        );

        // Hide from the public timeline (NOT deleted).
        $hidden = !$platformId || $this->meta->hideComment($platformId, $page->page_access_token);

        DB::table('comments')->where('id', $commentId)->update(['appeal_token' => $appealToken]);

        // Nascosta: conta come violazione. Un "falso positivo" la scala.
        if ($hidden && $socialUser) {
            $this->registerViolation($commentId, (array) $socialUser, (array) $page, $result, $logId, 'ai');
        } elseif (!$hidden) {
            $this->logger?->warning("Reportable comment #{$commentId}: Facebook did not hide it, violation not counted");
        }
    }

    /**
     * @param array<string,mixed> $page
     * @param array<string,mixed> $socialUser
     * @return array<string,mixed>
     */
    private function approveComment(int $commentId, ModerationResult $result, array $page = [], array $socialUser = [], int $logId = 0): array
    {
        // ── Fact-check: bozza di risposta editoriale anti-disinformazione ──
        // Il valore primario è proporre al moderatore una risposta già pronta,
        // quindi la bozza non deve MAI perdersi. Auto-pubblica solo con
        // confidenza alta E fonti verificate raggiungibili; in ogni altro caso
        // (inclusa la moderazione Sonnet, dove confidence resta 0) → coda umana.
        if ($result->factCheckSuggested && $result->factCheckDraft !== null) {
            $threshold = 0.90;
            try {
                $t = DB::table('app_settings')->where('key', 'fact_check_auto_publish_threshold')->value('value');
                if ($t !== null) $threshold = (float) $t;
            } catch (\Throwable) {}

            $highConfidence = $result->factCheckConfidence >= $threshold;

            // GATING COSTI: la ricerca web (costosa) parte SOLO se la confidenza è
            // già alta abbastanza da puntare all'auto-pubblicazione. Sotto soglia →
            // coda umana diretta con la bozza, senza spendere ricerche.
            //   Fase B: groundFactCheck (web search) → fonti reali candidate
            //   poi verifyAndFilterSources → tiene solo le esistenti+pertinenti
            //   (scarta URL inventate, soft-404 e pagine fuori tema).
            //   La ricerca è il giudizio DECISIVO: la valutazione precedente usa solo la
            //   memoria del modello. Auto-pubblica solo se la ricerca conferma che il claim
            //   è smentito (verdict 'refuted'); la bozza può essere corretta dalle fonti.
            $verifiedSources = [];
            $verdict         = null;
            if ($highConfidence) {
                $claimRow  = DB::table('comments')->where('id', $commentId)->first();
                $claim     = TagMasker::mask((string) ($claimRow->content ?? ''), TagMasker::decode($claimRow->message_tags ?? null));
                $grounding = $this->claude->groundFactCheck($claim, $result->factCheckDraft);
                $verdict   = $grounding['verdict'];
                if ($verdict === 'refuted') {
                    if ($grounding['draft'] !== null) $result->factCheckDraft = $grounding['draft'];
                    $verifiedSources = $this->claude->verifyAndFilterSources(
                        $claim, $result->factCheckDraft, $grounding['sources'],
                    );
                }
            }

            if ($highConfidence && count($verifiedSources) >= 1) {
                // Conserva solo le fonti verificate (le altre vengono scartate).
                // Solo queste fonti sono passate dalla ricerca web e dal controllo di pertinenza
                $verifiedSources = array_map(fn(array $src) => $src + ['verified' => true], $verifiedSources);
                $result->factCheckSources = $verifiedSources;

                // Pubblica automaticamente la bozza (solo testo editoriale, niente URL inline)
                $autoPublished = false;
                if (!$this->isDevMode() && !empty($page['page_access_token'])) {
                    $comment = DB::table('comments')->find($commentId);
                    if ($comment) {
                        $autoPublished = (bool) $this->meta->replyToComment(
                            $comment->platform_comment_id,
                            $result->factCheckDraft,
                            $page['page_access_token'],
                        );
                    }
                }

                if ($logId) {
                    DB::table('moderation_log')->where('id', $logId)->update([
                        'final_action'          => 'auto_fact_checked',
                        'removal_reply_sent'    => $autoPublished ? 1 : 0,
                        'removal_reply_text'    => $result->factCheckDraft,
                        'ai_fact_check_sources' => json_encode($verifiedSources),
                    ]);
                }

                DB::table('comments')->where('id', $commentId)->update([
                    'status'       => 'approved',
                    'processed_at' => date('Y-m-d H:i:s'),
                ]);

                $this->logger?->info(
                    "Comment #{$commentId} approved + fact-check auto-published " .
                    "(confidence: {$result->factCheckConfidence}, " . count($verifiedSources) . " fonti verificate, dev: " . ($this->isDevMode() ? 'yes' : 'no') . ")"
                );

                return [
                    'action'                => 'auto_fact_checked',
                    'comment_id'            => $commentId,
                    'fact_check_published'  => $autoPublished,
                    'fact_check_confidence' => $result->factCheckConfidence,
                    'verified_sources'      => count($verifiedSources),
                ];
            }

            // Non auto-pubblicato → coda umana con la bozza già pronta da rivedere.
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => 'escalated_human',
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            PushService::notifyLater('queue', (string) DB::table('comments')->where('id', $commentId)->value('content'));
            if ($logId) {
                DB::table('moderation_log')->where('id', $logId)->update(['final_action' => 'pending_human']);
            }

            $reason = match (true) {
                !$highConfidence      => "confidenza {$result->factCheckConfidence} < soglia {$threshold}",
                $verdict !== 'refuted' => "la ricerca web non conferma che il claim sia falso (esito: {$verdict})",
                default               => 'nessuna fonte verificata (URL inesistenti, soft-404 o non pertinenti)',
            };
            $this->logger?->info("Comment #{$commentId} → coda umana con bozza fact-check ({$reason})");

            return [
                'action'                => 'fact_check_queued_human',
                'comment_id'            => $commentId,
                'fact_check_confidence' => $result->factCheckConfidence,
                'reason'                => $reason,
            ];
        }

        // ── Whataboutism: bozza di risposta educativa che riporta in-topic ──
        // Mai auto-pubblicata: capire se una deviazione è davvero tale dipende dal
        // contesto, quindi la decisione resta sempre a un moderatore umano, che trova
        // la bozza già pronta da rivedere.
        if ($result->whataboutismSuggested && $result->whataboutismDraft !== null) {
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => 'escalated_human',
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            PushService::notifyLater('queue', (string) DB::table('comments')->where('id', $commentId)->value('content'));
            if ($logId) {
                DB::table('moderation_log')->where('id', $logId)->update(['final_action' => 'pending_human']);
            }

            $this->logger?->info("Comment #{$commentId} → coda umana con bozza whataboutism");

            return [
                'action'                  => 'whataboutism_queued_human',
                'comment_id'              => $commentId,
                'whataboutism_confidence' => $result->whataboutismConfidence,
            ];
        }

        // ── Approvazione normale (nessun fact-check / whataboutism) ──────
        DB::table('comments')->where('id', $commentId)->update([
            'status'       => 'approved',
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
        return ['action' => 'approved', 'comment_id' => $commentId, 'stage' => $result->stage];
    }

    // ──────────────────────────────────────────────────────────────────
    // Hide flow (GDPR-friendly default moderation action)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Hide a comment on Facebook (visible only to author + admins),
     * post an appeal reply as a sub-comment (also hidden from public),
     * and persist the moderation state.
     *
     * The appeal reply is posted BEFORE hiding so the thread is still
     * accessible when we write to it.
     *
     * @param array<string,mixed> $page
     * @param array<string,mixed> $socialUser
     * @return array<string,mixed>
     */
    private function executeHide(
        int              $commentId,
        array            $socialUser,
        array            $page,
        ModerationResult $result,
        int              $logId,
        string           $decidedBy,
        ?int             $adminUserId = null,
        bool             $reportable  = false,
        bool             $silent      = false,
        ?string          $replyText   = null,
    ): array {
        $devMode = $this->isDevMode();

        if ($devMode) {
            $this->logger?->info("[DEV MODE] Would hide comment #{$commentId}");
            DB::table('comments')->where('id', $commentId)->update([
                'status'       => $reportable ? 'hidden_reportable' : 'hidden',
                'is_dev'       => 1,
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            return ['action' => 'dev_flagged_hide', 'comment_id' => $commentId, 'dev_mode' => true];
        }

        $comment     = DB::table('comments')->find($commentId);
        $platformId  = $comment->platform_comment_id ?? '';
        $displayName = $socialUser['display_name'] ?? 'utente';

        // 1. Generate appeal token
        $appealToken = $this->generateAppealToken($commentId, $socialUser['id']);

        // 2. Post appeal reply (sub-comment, hidden from public) — skip if silent
        $replyOk = true;
        if (!$silent) {
            $replyOk = $this->postHideReply(
                platformCommentId: $platformId,
                displayName:       $displayName,
                publicReason:      $result->publicReason ?? $result->reason ?? '',
                appealToken:       $appealToken,
                pageToken:         $page['page_access_token'],
                reportable:        $reportable,
                logId:             $logId,
                customText:        $replyText,
            );
        }

        // 3. Hide the comment on Facebook — cattura l'esito reale (non assumere successo)
        $hideRes = ['ok' => true, 'error' => null];
        if ($platformId) {
            $hideRes = $this->meta->hideCommentResult($platformId, $page['page_access_token']);
            if (!$hideRes['ok']) {
                $this->logger?->warning("Comment #{$commentId}: Facebook ha rifiutato il nascondimento: {$hideRes['error']}");
            }
        }

        // Se Facebook ha rifiutato il nascondimento il commento è ANCORA pubblico:
        // non dichiarare un successo che non c'è. Lascia il commento in coda
        // (nessun cambio di stato, nessun incremento violazioni) per il retry.
        if (!$hideRes['ok']) {
            // Resta in coda: final_action torna allo stato "in attesa" (ENUM valido).
            DB::table('moderation_log')->where('id', $logId)->update([
                'final_action' => 'pending_human',
            ]);
            return [
                'action'        => 'hide_failed',
                'comment_id'    => $commentId,
                'fb_hidden'     => false,
                'fb_reply_sent' => $silent ? null : $replyOk,
                'fb_error'      => $hideRes['error'],
            ];
        }

        // 4. Persist state
        $status = $reportable ? 'hidden_reportable' : 'hidden';
        DB::table('comments')->where('id', $commentId)->update([
            'status'        => $status,
            'appeal_token'  => $appealToken,
            'processed_at'  => date('Y-m-d H:i:s'),
        ]);

        DB::table('moderation_log')->where('id', $logId)->update([
            'final_action' => 'hidden',
        ]);

        // 5. Contatore violazioni e sequenza ban
        [$newCount, $banAction] = $this->registerViolation(
            $commentId, $socialUser, $page, $result, $logId, $decidedBy, $adminUserId, $silent,
        );

        $this->logger?->info("Comment #{$commentId} hidden" . ($reportable ? ' [REPORTABLE]' : '') . ($banAction ? " + ban: {$banAction}" : ''));

        return [
            'action'        => $reportable ? 'hidden_reportable' : 'hidden',
            'comment_id'    => $commentId,
            'user_id'       => $socialUser['id'],
            'violations'    => $newCount,
            'decided_by'    => $decidedBy,
            'ban_action'    => $banAction,
            // Esito reale lato Facebook (per non dichiarare un successo che non c'è stato)
            'fb_hidden'     => $hideRes['ok'],
            'fb_reply_sent' => $silent ? null : $replyOk,
            'fb_error'      => null, // qui il nascondimento è riuscito: l'errore porta al return sopra
        ];
    }

    /**
     * Conta la violazione di un commento appena nascosto (una sola volta) e applica
     * la sequenza ban: avviso alla soglia, ban oltre.
     *
     * @param array<string,mixed> $socialUser
     * @param array<string,mixed> $page
     * @return array{0: int, 1: ?string} violazioni dell'utente ed eventuale azione di ban
     */
    private function registerViolation(
        int $commentId, array $socialUser, array $page, ModerationResult $result,
        int $logId, string $decidedBy, ?int $adminUserId = null, bool $silent = false,
    ): array {
        $platformId  = (string) (DB::table('comments')->where('id', $commentId)->value('platform_comment_id') ?? '');
        $displayName = $socialUser['display_name'] ?? 'utente';

        $current = (int) (DB::table('social_users')->where('id', $socialUser['id'])->value('violation_count') ?? 0);
        if (!$this->claimViolation($commentId, counted: true)) {
            return [$current, null];
        }
        $newCount = $current + 1;
        DB::table('social_users')->where('id', $socialUser['id'])->update([
            'violation_count'   => $newCount,
            'last_violation_at' => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        // Read recidivism threshold from settings
        $recidivismLimit = (int) ($_ENV['RECIDIVISM_COMMENT_BAN_LIMIT'] ?? 3);
        try {
            $dbVal = DB::table('app_settings')
                ->where('key', 'recidivism_comment_ban_limit')->value('value');
            if ($dbVal !== null) $recidivismLimit = max(1, (int) $dbVal);
        } catch (\Throwable) {}

        // Sequenza ban (parallela alla moderazione), in aggiunta alla notifica
        // di rimozione (con appello) già inviata sopra:
        //   violazioni < soglia            → solo nascondi
        //   violazioni == soglia (set-recid) → nascondi + AVVISO ban imminente
        //   violazioni  > soglia            → nascondi + BAN + notifica ban
        // es. soglia=3: viol. 1,2 → nascondi; viol. 3 → avviso; viol. 4+ → ban.
        $banAction   = null;
        $canNotify   = !$silent && $platformId && !empty($page['page_access_token']);
        if ($newCount > $recidivismLimit) {
            $banAction = $this->ban->applyUserBan(
                socialUserId: $socialUser['id'],
                pageId:       isset($page['id']) ? (int) $page['id'] : null,
                logId:        $logId,
                commentId:    $commentId,
                decidedBy:    $decidedBy,
                adminUserId:  $adminUserId,
                reason:       "Recidivista: {$newCount} violazioni",
                categories:   $result->categories,
            );

            // Notifica ban (senza appello) — solo se il ban è stato realmente applicato
            if ($canNotify && $banAction === 'user_temp_banned') {
                $cfg       = $this->ban->getConfig();
                $banLevel  = $this->ban->countUserBans($socialUser['id']); // include il ban appena inserito = livello applicato
                $duration  = $this->formatBanDuration($banLevel, $cfg);
                $banStatus = $this->ban->getUserBanStatus($socialUser['id']);
                $this->postBanNotificationReply(
                    platformCommentId: $platformId,
                    displayName:       $displayName,
                    duration:          $duration,
                    expiresAt:         $banStatus['expires_at'] ?? null,
                    pageToken:         $page['page_access_token'],
                );
            }
        } elseif ($newCount === $recidivismLimit) {
            // Soglia raggiunta: avvisa che la prossima violazione farà scattare il ban
            if ($canNotify) {
                $this->postBanWarningReply($platformId, $displayName, $page['page_access_token']);
            }
        }

        return [$newCount, $banAction];
    }

    /**
     * Post the appeal reply as a sub-comment on the hidden comment.
     * Since the parent comment is still visible at call time, the reply
     * will be threaded under it and remain visible only to the author.
     */
    private function postHideReply(
        string $platformCommentId,
        string $displayName,
        string $publicReason,
        string $appealToken,
        string $pageToken,
        bool   $reportable,
        int    $logId,
        ?string $customText = null,
    ): bool {
        // Testo scritto dal moderatore (modale "Nascondi e rispondi"): azione esplicita,
        // quindi non dipende dall'impostazione dell'avviso automatico.
        $custom = trim((string) $customText);

        // Respect admin setting — default ON (GDPR recommended)
        try {
            $enabled = DB::table('app_settings')->where('key', 'removal_reply_enabled')->value('value');
            if ($custom === '' && $enabled !== null && !(bool)(int)$enabled) {
                DB::table('moderation_log')->where('id', $logId)->update([
                    'removal_reply_sent' => 0,
                    'removal_reply_text' => null,
                ]);
                return true; // disabilitato di proposito: non è un fallimento
            }
        } catch (\Throwable) {}

        $baseUrl   = AppUrl::clean(DB::table('app_settings')->where('key', 'app_url')->value('value'))
            ?: AppUrl::clean($_ENV['APP_URL'] ?? '');
        $appealUrl = "{$baseUrl}/appeal?token={$appealToken}";
        $reason    = rtrim($publicReason ?: 'non rispetta le linee guida della nostra community', '.');
        // Testo del moderatore: il link di ricorso viene sempre accodato in fondo.
        $message   = $custom !== ''
            ? $custom . "\n\n" . str_replace('{appeal_url}', $appealUrl, $this->splitHideTemplate($reportable)[1])
            : $this->buildHideReply($displayName, $reason, $appealUrl, $reportable);

        $sent = $this->meta->replyToComment($platformCommentId, $message, $pageToken);

        DB::table('moderation_log')->where('id', $logId)->update([
            'removal_reply_sent' => $sent ? 1 : 0,
            'removal_reply_text' => $message,
        ]);

        return $sent;
    }

    /**
     * Builds the hide-reply message from DB templates (PRO: customisable).
     * Falls back to hardcoded defaults when keys are absent.
     * Placeholders: {nome}, {reason}, {appeal_url}
     */
    private function buildHideReply(
        string $displayName,
        string $reason,
        string $appealUrl,
        bool   $reportable,
    ): string {
        return str_replace(
            ['{nome}', '{reason}', '{appeal_url}'],
            [$displayName, $reason, $appealUrl],
            $this->hideReplyTemplate($reportable),
        );
    }

    /** Template dell'avviso di nascondimento (DB se personalizzato, altrimenti default). */
    private function hideReplyTemplate(bool $reportable): string
    {
        $settingKey = $reportable
            ? 'hide_reportable_reply_template'
            : 'hide_reply_template';

        $defaultNormal =
            "Ciao {nome}, il tuo commento \u{00e8} stato temporaneamente nascosto perch\u{00e9} {reason}.\n\n" .
            "Se ritieni che ci sia un errore, puoi richiedere una revisione: {appeal_url}";

        $defaultReportable =
            "Ciao {nome}, il tuo commento \u{00e8} stato temporaneamente nascosto perch\u{00e9} {reason}.\n\n" .
            "\u{26a0}\u{fe0f} Il contenuto \u{00e8} stato segnalato per valutazione legale da parte della redazione.\n\n" .
            "Se ritieni che ci sia un errore, puoi richiedere una revisione: {appeal_url}";

        $template = $reportable ? $defaultReportable : $defaultNormal;

        try {
            $tpl = DB::table('app_settings')->where('key', $settingKey)->value('value');
            if (!empty($tpl)) {
                $template = $tpl;
            }
        } catch (\Throwable) {}

        return $template;
    }

    /**
     * Separa il template in [corpo modificabile, blocco con il link di ricorso],
     * senza il segnaposto {nome} (solo per "Nascondi e rispondi").
     * Le righe che contengono {appeal_url} formano il blocco ricorso (accodato in fondo
     * al testo del moderatore); il resto è il corpo mostrato nel modale.
     *
     * @return array{0:string,1:string}
     */
    private function splitHideTemplate(bool $reportable): array
    {
        $body   = [];
        $appeal = [];
        foreach (preg_split('/\R/', $this->hideReplyTemplate($reportable)) ?: [] as $line) {
            if (str_contains($line, '{appeal_url}')) { $appeal[] = $line; } else { $body[] = $line; }
        }
        $appealText = trim(implode("\n", $appeal));
        if ($appealText === '') {
            $appealText = 'Se ritieni che ci sia un errore, puoi richiedere una revisione: {appeal_url}';
        }
        // Usato solo dalla revisione manuale: niente nome utente nel testo.
        return [$this->stripName(trim(implode("\n", $body))), $this->stripName($appealText)];
    }

    /**
     * Anteprima dell'avviso per il modale "Nascondi e rispondi": template già compilato
     * (nome utente + motivo pubblico dell'AI), SENZA link di ricorso, che viene accodato
     * all'invio.
     *
     * @return array<string,mixed>
     */
    public function hideReplyPreview(int $commentId): array
    {
        $comment = DB::table('comments')->find($commentId);
        if (!$comment) return ['error' => 'Comment not found'];

        $log = DB::table('moderation_log')
            ->where('comment_id', $commentId)
            ->orderByDesc('id')
            ->first();

        $reason      = rtrim(trim((string) ($log->ai_public_reason ?? '')), '. ');
        if ($reason === '') {
            $reason = 'non rispetta le linee guida della nostra community';
        }

        [$body, $appeal] = $this->splitHideTemplate(false);

        return [
            'text'           => str_replace('{reason}', $reason, $body),
            'appeal_preview' => str_replace('{appeal_url}', '[link per il ricorso]', $appeal),
        ];
    }

    /**
     * Generate a signed appeal token for a hidden comment.
     * Format: base64(commentId:userId:expires:hmac)
     * No external library required.
     */
    private function generateAppealToken(int $commentId, int $socialUserId): string
    {
        $expires = time() + (86400 * 30); // 30 days
        $secret  = $this->requireAppSecret();
        $payload = "{$commentId}:{$socialUserId}:{$expires}";
        $sig     = hash_hmac('sha256', $payload, $secret);
        return rtrim(base64_encode("{$payload}:{$sig}"), '=');
    }

    /**
     * Verify and decode an appeal token.
     * Returns ['comment_id' => int, 'social_user_id' => int] or null if invalid/expired.
     *
     * @return array<string,mixed>
     */
    public function verifyAppealToken(string $token): ?array
    {
        try {
            $decoded = base64_decode(str_pad($token, strlen($token) + (4 - strlen($token) % 4) % 4, '='));
            [$commentId, $socialUserId, $expires, $sig] = explode(':', $decoded, 4);

            $secret   = $this->requireAppSecret();
            $payload  = "{$commentId}:{$socialUserId}:{$expires}";
            $expected = hash_hmac('sha256', $payload, $secret);

            if (!hash_equals($expected, $sig)) return null;
            if ((int) $expires < time()) return null;

            return ['comment_id' => (int) $commentId, 'social_user_id' => (int) $socialUserId];
        } catch (\Throwable) {
            return null;
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Edited comment re-analysis
    // ──────────────────────────────────────────────────────────────────

    /**
     * Handle a webhook 'edited' event.
     *
     * Un commento nascosto resta nascosto: viene segnato come modificato e rivisto da un
     * moderatore (markModified). Gli altri vengono eventualmente rivalutati dopo un'attesa.
     *
     * @param array<string,mixed> $page
     * @param array<string,mixed> $webhookComment
     * @return array<string,mixed>
     */
    private function processEditedComment(array $webhookComment, array $page): array
    {
        $platformId = $webhookComment['id'] ?? '';

        // Fetch current text from Graph API (not in the webhook payload)
        $fresh = $this->meta->getComment($platformId, $page['page_access_token']);
        if (empty($fresh['message'])) {
            $this->logger?->warning("Edited comment {$platformId}: could not fetch updated text");
            return ['action' => 'edit_skipped_no_text', 'platform_comment_id' => $platformId];
        }

        $newText = $fresh['message'];

        // Find existing comment record by platform_comment_id
        $existing = DB::table('comments')
            ->where('platform_comment_id', $platformId)
            ->first();

        if (!$existing) {
            // Never seen before — treat as new comment
            $webhookComment['message'] = $newText;
            $webhookComment['verb']    = 'add';
            return $this->processWebhookComment($webhookComment, $page);
        }

        $isHidden = in_array($existing->status, self::HIDDEN_EDIT_STATUSES, true);
        if ($isHidden && hash('sha256', $newText) === $existing->content_hash) {
            return ['action' => 'edit_unchanged', 'comment_id' => $existing->id];
        }

        // Log the edit event
        $policy = DB::table('policies')->where('is_active', 1)->first();
        DB::table('moderation_log')->insertGetId([
            'comment_id'   => $existing->id,
            'stage'        => 'system',
            'policy_id'    => $policy->id ?? 1,
            'human_note'   => "Comment edited by user. New text: \"{$newText}\"",
            'final_action' => 'comment_edited',
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        // Il testo di una segnalazione va messo al sicuro prima di sovrascriverlo.
        RetentionService::holdIfReportable((int) $existing->id);

        if ($isHidden) {
            if (!DB::schema()->hasColumn('comments', 'modified_at')) {
                $this->logger?->error("Edited hidden comment #{$existing->id}: migration 018 missing, left hidden");
                return ['action' => 'edit_logged', 'comment_id' => $existing->id, 'recheck_scheduled' => false];
            }
            return $this->markModified($existing, $newText);
        }

        // Update stored text
        $update = [
            'content'      => $newText,
            'content_hash' => hash('sha256', $newText),
        ];

        $cfg = $this->editRecheckConfig();
        $watched = ($existing->status === 'approved' && $cfg['approved'])
                || ($existing->status === 'escalated_human' && $cfg['queue']);
        if ($cfg['enabled'] && $watched) {
            // Ogni modifica fa ripartire l'attesa, ma entro un massimo dalla prima: ritoccando di
            // continuo non si evita la rianalisi. Nessuna attesa per chi ha precedenti.
            // Il testo di riferimento è quello già valutato (fissato alla prima modifica).
            $first = time();
            if (DB::schema()->hasColumn('comments', 'edit_first_at')) {
                if (!empty($existing->edit_recheck_at) && !empty($existing->edit_first_at)) {
                    $first = (int) strtotime((string) $existing->edit_first_at);
                }
                $update['edit_first_at'] = date('Y-m-d H:i:s', $first);
            }
            $update['edit_recheck_at'] = $this->recheckDueAt((int) $existing->id, (int) $existing->social_user_id, $cfg['delay'], $first);
            if (empty($existing->edit_recheck_at)) {
                $update['edit_baseline_hash'] = $existing->content_hash;
                $update['edit_baseline_norm'] = $this->normalizedHash((string) $existing->content);
            }
        }
        DB::table('comments')->where('id', $existing->id)->update($update);

        // La rianalisi avviene dopo il ritardo configurato (recheckEditedComments)
        return ['action' => 'edit_logged', 'comment_id' => $existing->id, 'recheck_scheduled' => isset($update['edit_recheck_at'])];
    }

    /** Quando rianalizzare un commento modificato: subito se l'autore o il commento hanno precedenti. */
    private function recheckDueAt(int $commentId, int $socialUserId, int $delayMinutes, ?int $firstEdit = null): string
    {
        $record = (int) (DB::table('social_users')->where('id', $socialUserId)->value('violation_count') ?? 0) > 0
            || $this->ban->countUserBans($socialUserId) > 0
            || DB::table('moderation_log')->where('comment_id', $commentId)->where('final_action', 'hidden')->exists();
        if ($record) {
            return date('Y-m-d H:i:s');
        }
        $latest = ($firstEdit ?? time()) + $delayMinutes * 60 * self::EDIT_RECHECK_MAX_FACTOR;
        return date('Y-m-d H:i:s', min(time() + $delayMinutes * 60, $latest));
    }

    /**
     * Ultimo commento dello stesso utente con lo stesso testo GIÀ GIUDICATO. Per un commento
     * nascosto e poi modificato vale il testo originale, non quello nuovo ancora da rivedere.
     *
     * @return \stdClass|null
     */
    private function priorWithSameText(int $socialUserId, string $hash): ?object
    {
        $base = fn() => DB::table('comments')->where('social_user_id', $socialUserId)->orderByDesc('id');
        if (!DB::schema()->hasColumn('comments', 'previous_content')) {
            return $base()->where('content_hash', $hash)->first();
        }
        $prior = $base()->where('content_hash', $hash)->whereNull('previous_content')->first();
        foreach ($base()->whereNotNull('previous_content')->whereIn('status', self::HIDDEN_EDIT_STATUSES)->get() as $edited) {
            if (hash('sha256', (string) $edited->previous_content) === $hash && (!$prior || $edited->id > $prior->id)) {
                return $edited;
            }
        }
        return $prior;
    }

    // ──────────────────────────────────────────────────────────────────
    // Commenti nascosti poi modificati: restano nascosti, decide un moderatore
    // ──────────────────────────────────────────────────────────────────

    /**
     * Salva il nuovo testo e segna il commento come da rivedere. Non tocca stato, violazioni,
     * ban né Facebook. Il parere dell'AI, se attivo, arriva dopo l'attesa configurata.
     *
     * @param \stdClass $existing riga di `comments` prima della modifica
     * @return array{action: string, comment_id: int}
     */
    private function markModified(object $existing, string $newText): array
    {
        $original = (string) ($existing->previous_content ?? $existing->content);
        $update = [
            'content'            => $newText,
            'content_hash'       => hash('sha256', $newText),
            'edit_recheck_at'    => null,
            'edit_baseline_hash' => null,
            'edit_baseline_norm' => null,
            'modified_at'        => null,
            'previous_content'   => null,
            'modified_ai'        => null,
            'modified_ai_at'     => null,
        ];
        // Stesse parole del testo moderato (o ripristinato): non c'è nulla di nuovo da rivedere.
        $changed = $this->normalizedHash($newText) !== $this->normalizedHash($original);
        if ($changed) {
            $cfg = $this->editRecheckConfig();
            // La data resta quella della prima modifica: ritoccare non fa scivolare in fondo alla coda.
            $update['modified_at']      = $existing->modified_at ?? date('Y-m-d H:i:s');
            $update['previous_content'] = $original;
            $update['modified_ai_at']   = $cfg['enabled'] ? date('Y-m-d H:i:s', time() + $cfg['delay'] * 60) : null;
        }
        $written = DB::table('comments')->where('id', $existing->id)
            ->whereIn('status', self::HIDDEN_EDIT_STATUSES)->update($update);
        $status = (string) DB::table('comments')->where('id', $existing->id)->value('status');
        if ($written === 0 && !in_array($status, self::HIDDEN_EDIT_STATUSES, true)) {
            // Ripristinato mentre arrivava la modifica: vale il percorso dei commenti visibili.
            $cfg = $this->editRecheckConfig();
            DB::table('comments')->where('id', $existing->id)->update([
                'content'            => $newText,
                'content_hash'       => hash('sha256', $newText),
                'edit_recheck_at'    => $cfg['enabled'] && $cfg['approved'] ? $this->recheckDueAt((int) $existing->id, (int) $existing->social_user_id, $cfg['delay']) : null,
                'edit_baseline_hash' => $existing->content_hash,
                'edit_baseline_norm' => $this->normalizedHash((string) $existing->content),
            ]);
            return ['action' => 'edit_logged', 'comment_id' => (int) $existing->id];
        }

        return ['action' => $changed ? 'edit_awaits_review' : 'edit_unchanged', 'comment_id' => (int) $existing->id];
    }

    /**
     * Toglie il segno "modificato". Il testo originale si scarta solo quando il commento
     * torna visibile; finché resta nascosto serve a chi dovrà riesaminarlo.
     */
    public static function clearModified(int $commentId, bool $forgetOriginal, ?string $onlyHash = null): void
    {
        if (!DB::schema()->hasColumn('comments', 'modified_at')) return;
        $update = ['modified_at' => null, 'modified_ai' => null, 'modified_ai_at' => null];
        if ($forgetOriginal) {
            $update['previous_content'] = null;
        }
        $query = DB::table('comments')->where('id', $commentId);
        if ($onlyHash !== null) {
            $query->where('content_hash', $onlyHash);   // una modifica più recente resta da rivedere
        }
        $query->update($update);
    }

    /**
     * Parere dell'AI sul testo nuovo: stessa pipeline, ma il risultato è solo un'indicazione
     * per il moderatore (non entra nel registro di moderazione e non esegue azioni).
     *
     * @param \stdClass $comment
     * @return 'reanalysed'|'unchanged'
     */
    private function adviseOne(object $comment): string
    {
        $page = DB::table('connected_pages')->find($comment->page_id);
        if (!$page || empty($comment->modified_at) || !$this->editRecheckConfig()['enabled']
            || !in_array($comment->status, self::HIDDEN_EDIT_STATUSES, true)) {
            DB::table('comments')->where('id', $comment->id)->update(['modified_ai_at' => null]);
            return 'unchanged';
        }

        $text = (string) $comment->content;
        $fresh = $this->meta->getComment($comment->platform_comment_id, $page->page_access_token);
        if (empty($fresh['message'])) {
            // Cancellato o non leggibile: inutile interrogare l'AI, decide un moderatore.
            DB::table('comments')->where('id', $comment->id)->update(['modified_ai_at' => null]);
            return 'unchanged';
        }
        if ($fresh['message'] !== $text) {
            // Cambiato ancora senza che il webhook sia arrivato.
            RetentionService::holdIfReportable((int) $comment->id);
            $text = (string) $fresh['message'];
            DB::table('comments')->where('id', $comment->id)->update(['content' => $text, 'content_hash' => hash('sha256', $text)]);
        }

        [$result, $policy] = $this->analyzeExisting($comment, $page, $text);

        // Deciso o modificato mentre l'AI rispondeva: il parere non vale più.
        $current = DB::table('comments')->where('id', $comment->id)
            ->where('content_hash', hash('sha256', $text))->whereNotNull('modified_at')
            ->whereIn('status', self::HIDDEN_EDIT_STATUSES)->first();
        if (!$current) {
            return 'unchanged';
        }

        // Testo nuovo accettabile con sicurezza: torna visibile e la violazione si toglie.
        // Le segnalazioni (anche nascoste da un moderatore) restano a un umano.
        // Una sola volta per commento, e solo se poi le modifiche del commento visibile vengono
        // ricontrollate: altrimenti si alterna insulto e scuse senza arrivare mai al ban.
        $cfg = $this->editRecheckConfig();
        if ($current->status === 'hidden' && ($current->reportable_at ?? null) === null
            && $result->stage !== 'human' && $result->decision === 'allow'
            && !$result->factCheckSuggested && !$result->whataboutismSuggested
            && $cfg['approved'] && !$this->isDevMode()
            && !DB::table('moderation_log')->where('comment_id', $comment->id)->where('human_note', self::AUTO_RESTORE_NOTE)->exists()) {
            DB::table('comments')->where('id', $comment->id)->update(['modified_ai_at' => null]);
            try {
                $this->decideModified((int) $comment->id, 'accept', hash('sha256', $text), null, ai: $result, policyId: (int) $policy->id);
                return 'reanalysed';
            } catch (\DomainException $e) {
                $this->logger?->info("Comment #{$comment->id}: automatic restore skipped: " . $e->getMessage());
                return 'unchanged';
            } catch (\RuntimeException $e) {
                // Facebook non risponde: niente tentativi all'infinito, resta il parere per un moderatore.
                $this->logger?->warning("Comment #{$comment->id}: automatic restore failed: " . $e->getMessage());
            }
        }

        $held = false;
        if ($result->decision === 'reportable') {
            // Come per ogni possibile reato: protetto subito; si toglie solo se un moderatore accetta.
            $held = $current->reportable_at === null;
            RetentionService::holdReport((int) $comment->id);
        }

        DB::table('comments')->where('id', $comment->id)
            ->where('content_hash', hash('sha256', $text))->whereNotNull('modified_at')
            ->update([
                'modified_ai_at' => null,
                'modified_ai'    => json_encode([
                    'decision'   => $result->stage === 'human' && $result->decision !== 'reportable' ? 'uncertain' : $result->decision,
                    'confidence' => $result->confidence,
                    'reason'     => $result->reason,
                    'categories' => $result->categories,
                    'model'      => $result->model,
                    'held'       => $held,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        return 'reanalysed';
    }

    /**
     * Decisione su un commento nascosto e poi modificato, di un moderatore o (solo `accept`,
     * con $ai valorizzato) della rianalisi automatica.
     * `accept` lo rende visibile e toglie la violazione; `keep` toglie solo il segno.
     *
     * @return array{action: string, comment_id: int}
     * @throws \DomainException se non è più decidibile o il testo non è quello visto
     * @throws \RuntimeException se Facebook non risponde
     */
    public function decideModified(
        int $commentId, string $decision, string $seenHash, ?int $adminUserId, string $note = '',
        ?ModerationResult $ai = null, ?int $policyId = null,
    ): array
    {
        $comment = DB::table('comments')->find($commentId);
        if (!$comment || empty($comment->modified_at) || !in_array($comment->status, ['hidden', 'hidden_reportable'], true)) {
            throw new \DomainException('Questo commento non è più in attesa di revisione: aggiorna la pagina.');
        }
        if (!hash_equals((string) $comment->content_hash, $seenHash)) {
            throw new \DomainException('Il testo è cambiato nel frattempo: aggiorna e rileggi.');
        }

        if ($decision !== 'accept') {
            RetentionService::holdIfReportable($commentId);
            self::clearModified($commentId, forgetOriginal: false, onlyHash: $seenHash);
            return ['action' => 'modified_kept_hidden', 'comment_id' => $commentId];
        }

        $dev  = $this->isDevMode();
        $page = DB::table('connected_pages')->find($comment->page_id);
        if (!$dev) {
            if (!$page) {
                throw new \RuntimeException('Pagina non trovata.');
            }
            // Si accetta solo il testo che il moderatore ha letto.
            $fresh = $this->meta->getComment($comment->platform_comment_id, $page->page_access_token);
            if (empty($fresh['message'])) {
                throw new \RuntimeException('Impossibile leggere il commento su Facebook: riprova.');
            }
            if ($fresh['message'] !== $comment->content) {
                RetentionService::holdIfReportable($commentId);
                $this->markModified($comment, (string) $fresh['message']);
                throw new \DomainException('Il testo è cambiato su Facebook: aggiorna e rileggi.');
            }
        }

        RetentionService::holdIfReportable($commentId);

        // Prenota la decisione: due clic non devono togliere due violazioni.
        $claimed = DB::table('comments')->where('id', $commentId)->whereNotNull('modified_at')
            ->where('content_hash', $seenHash)->update(['modified_at' => null]);
        if ($claimed === 0) {
            throw new \DomainException('Questo commento è già stato gestito.');
        }
        if (!$dev && !$this->meta->unhideComment($comment->platform_comment_id, $page->page_access_token)) {
            DB::table('comments')->where('id', $commentId)->update(['modified_at' => $comment->modified_at]);
            throw new \RuntimeException('Facebook non ha reso visibile il commento: riprova.');
        }

        // Rilettura dopo la prenotazione: l'autore può aver modificato mentre si rendeva visibile.
        $now = date('Y-m-d H:i:s');
        $changed = false;
        if (!$dev) {
            $after = $this->meta->getComment($comment->platform_comment_id, $page->page_access_token);
            if (!empty($after['message']) && $after['message'] !== $comment->content) {
                $current = DB::table('comments')->find($commentId);
                if ($current) {
                    $this->markModified($current, (string) $after['message']);
                }
                $changed = true;
            }
        }
        $current = DB::table('comments')->find($commentId);
        $approved = !$changed && DB::table('comments')->where('id', $commentId)
            ->where('content_hash', $seenHash)->whereNull('modified_at')
            ->whereIn('status', ['hidden', 'hidden_reportable'])
            ->update(['status' => 'approved', 'processed_at' => $now, 'is_dev' => $dev ? 1 : (int) ($comment->is_dev ?? 0)]) === 1;
        if (!$approved) {
            $row = DB::table('comments')->find($commentId);
            if (($row->status ?? '') === 'approved') {
                // Ripristinato da un'altra azione nel frattempo: non va nascosto di nuovo.
                throw new \DomainException('Questo commento è già stato gestito.');
            }
            // Il segno tolto dalla prenotazione va rimesso (es. ricorso arrivato nel frattempo).
            DB::table('comments')->where('id', $commentId)->whereNull('modified_at')
                ->whereIn('status', self::HIDDEN_EDIT_STATUSES)->whereNotNull('previous_content')
                ->update(['modified_at' => $comment->modified_at]);
            if (!$dev && !$this->meta->hideComment($comment->platform_comment_id, $page->page_access_token)) {
                $this->logger?->error("Comment #{$commentId}: changed during acceptance and could not be hidden again");
                throw new \RuntimeException('Il testo è cambiato e Facebook non ha nascosto di nuovo il commento: controllalo subito su Facebook.');
            }
            throw new \DomainException('Il commento è cambiato nel frattempo: resta nascosto, aggiorna e rileggi.');
        }

        // Una segnalazione resta protetta col testo originale. Si toglie solo la protezione nata
        // dal parere AI sul testo nuovo, che il moderatore ha appena giudicato accettabile.
        $advice = json_decode((string) ($current->modified_ai ?? ''), true);
        if (!empty($advice['held'])) {
            RetentionService::releaseReport($commentId);
        }
        self::clearModified($commentId, forgetOriginal: true);
        if (!$dev) {
            $this->applyRestoreSideEffects($commentId, (int) $comment->social_user_id);
        }
        if ($ai !== null) {
            DB::table('moderation_log')->insert([
                'comment_id'    => $commentId,
                'stage'         => $ai->stage,
                'policy_id'     => $policyId ?? 1,
                'ai_decision'   => $ai->decision,
                'ai_confidence' => $ai->confidence,
                'ai_reason'     => $ai->reason,
                'ai_categories' => json_encode($ai->categories),
                'ai_model'      => $ai->model,
                'human_note'    => self::AUTO_RESTORE_NOTE,
                'final_action'  => 'approved',
                'created_at'    => $now,
            ]);
            AuditService::log(null, 'comment.restore', [
                'comment_id'     => $commentId,
                'social_user_id' => (int) $comment->social_user_id,
                'note'           => 'Rianalisi automatica: testo modificato accettato',
                'details'        => ['status_before' => $comment->status, 'status_after' => 'approved', 'ai_model' => $ai->model],
            ]);
        } else {
            DB::table('moderation_log')->insert([
                'comment_id'       => $commentId,
                'stage'            => 'human',
                'policy_id'        => DB::table('policies')->where('is_active', 1)->value('id') ?? 1,
                'human_user_id'    => $adminUserId,
                'human_decision'   => 'unhide',
                'human_note'       => $note !== '' ? $note : 'Testo modificato accettato',
                'human_decided_at' => $now,
                'final_action'     => 'approved',
                'created_at'       => $now,
            ]);
        }

        return ['action' => 'modified_accepted', 'comment_id' => $commentId];
    }

    // ──────────────────────────────────────────────────────────────────
    // Rianalisi differita dei commenti modificati (cron: bin/recheck-edits.php)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Rianalizza i commenti approvati o in coda modificati da almeno 5 minuti.
     * Rilegge il testo da Facebook e chiama l'AI solo se differisce da quello già valutato.
     *
     * @return array{checked:int, reanalysed:int, unchanged:int, failed:int}
     */
    public function recheckEditedComments(int $limit = 20): array
    {
        $stats = ['checked' => 0, 'reanalysed' => 0, 'unchanged' => 0, 'failed' => 0];

        $due = DB::table('comments')
            ->whereNotNull('edit_recheck_at')
            ->where('edit_recheck_at', '<=', date('Y-m-d H:i:s'))
            ->orderBy('edit_recheck_at')
            ->limit($limit)
            ->get();

        foreach ($due as $comment) {
            $stats['checked']++;
            try {
                $outcome = $this->recheckOne($comment);
                $stats[$outcome]++;
            } catch (\Throwable $e) {
                $stats['failed']++;
                $this->logger?->error("Edit recheck comment #{$comment->id} failed: " . $e->getMessage());
                // Riprova al prossimo giro invece di perdere il controllo
                DB::table('comments')->where('id', $comment->id)->update([
                    'edit_recheck_at' => date('Y-m-d H:i:s', time() + self::EDIT_RECHECK_DELAY),
                ]);
            }
        }

        // Commenti nascosti e modificati: ripristino se il testo nuovo passa, altrimenti parere.
        if (DB::schema()->hasColumn('comments', 'modified_ai_at')) {
            $advice = DB::table('comments')
                ->whereNotNull('modified_ai_at')
                ->where('modified_ai_at', '<=', date('Y-m-d H:i:s'))
                ->orderBy('modified_ai_at')
                ->limit($limit)
                ->get();
            foreach ($advice as $comment) {
                $stats['checked']++;
                try {
                    $stats[$this->adviseOne($comment)]++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $this->logger?->error("Edit advice comment #{$comment->id} failed: " . $e->getMessage());
                    DB::table('comments')->where('id', $comment->id)->update([
                        'modified_ai_at' => date('Y-m-d H:i:s', time() + self::EDIT_RECHECK_DELAY),
                    ]);
                }
            }
        }

        return $stats;
    }

    /**
     * Hash delle sole parole del testo: ignora maiuscole, accenti, punteggiatura e spazi
     * (emoji e simboli restano). Due testi con lo stesso hash dicono le stesse parole.
     */
    private function normalizedHash(string $text): string
    {
        $t = mb_strtolower($text);
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($t, \Normalizer::FORM_D);
            if (is_string($d)) {
                $t = (string) preg_replace('/\p{Mn}+/u', '', $d);
            }
        }
        $t = trim((string) preg_replace('/[\p{P}\p{Z}\p{C}]+/u', ' ', $t));
        return hash('sha256', $t);
    }

    /**
     * @param \stdClass $comment
     * @return 'reanalysed'|'unchanged'|'failed'
     */
    private function recheckOne(object $comment): string
    {
        $clear = ['edit_recheck_at' => null, 'edit_baseline_hash' => null, 'edit_baseline_norm' => null];

        $page = DB::table('connected_pages')->find($comment->page_id);
        $status = (string) $comment->status;
        $cfg = $this->editRecheckConfig();
        $watched = ($status === 'approved' && $cfg['approved']) || ($status === 'escalated_human' && $cfg['queue']);
        if (!$page || !$cfg['enabled'] || !$watched) {
            // Nel frattempo è stato nascosto/deciso: niente da fare
            DB::table('comments')->where('id', $comment->id)->update($clear);
            return 'unchanged';
        }

        // Testo attuale su Facebook (può essere cambiato ancora dopo il webhook)
        $fresh = $this->meta->getComment($comment->platform_comment_id, $page->page_access_token);
        $text  = (string) ($fresh['message'] ?? '');
        if ($text === '') {
            throw new \RuntimeException('testo aggiornato non disponibile');
        }

        $hash = hash('sha256', $text);
        if ($hash !== $comment->content_hash) {
            DB::table('comments')->where('id', $comment->id)->update(['content' => $text, 'content_hash' => $hash]);
        }
        if ($hash === $comment->edit_baseline_hash) {
            // Modificato e poi riportato al testo già valutato
            DB::table('comments')->where('id', $comment->id)->update($clear);
            return 'unchanged';
        }

        if (!empty($comment->edit_baseline_norm) && $this->normalizedHash($text) === $comment->edit_baseline_norm) {
            // Stesse parole (cambiano solo maiuscole, punteggiatura, spazi o accenti): niente rianalisi
            DB::table('comments')->where('id', $comment->id)->update($clear);
            return 'unchanged';
        }

        [$result, $policy, $socialUser, $pageArr] = $this->analyzeExisting($comment, $page, $text);

        // Modificato di nuovo mentre l'AI rispondeva: un via libera sul testo vecchio non basta.
        $latest = DB::table('comments')->find($comment->id);
        $moved  = $latest !== null && $latest->content_hash !== $hash;
        if ($moved && $result->stage !== 'human' && $result->decision === 'allow') {
            DB::table('comments')->where('id', $comment->id)->update(['edit_recheck_at' => date('Y-m-d H:i:s')]);
            return 'unchanged';
        }

        DB::table('comments')->where('id', $comment->id)->update($clear);
        $this->applyReanalysis($comment, $status, $result, $policy, $cfg, 'Rianalisi dopo modifica', $socialUser, $pageArr, newText: true);

        if ($moved) {
            if ($result->decision === 'reportable' && ($latest->reportable_at ?? null) === null
                && DB::schema()->hasColumn('comments', 'reportable_content')) {
                DB::table('comments')->where('id', $comment->id)->update(['reportable_content' => $text]);
            }
            $now = DB::table('comments')->find($comment->id);
            if ($now !== null && in_array($now->status, self::HIDDEN_EDIT_STATUSES, true)) {
                // Nascosto per il testo analizzato: quello più recente segue il percorso dei nascosti.
                $judged = clone $now;
                $judged->content      = $text;
                $judged->content_hash = $hash;
                $this->markModified($judged, (string) $latest->content);
            } else {
                DB::table('comments')->where('id', $comment->id)->update([
                    'edit_recheck_at'    => date('Y-m-d H:i:s'),
                    'edit_baseline_hash' => $hash,
                    'edit_baseline_norm' => $this->normalizedHash($text),
                ]);
            }
        }
        return 'reanalysed';
    }

    /**
     * Esegue la pipeline AI su un commento già salvato (stessi prompt, soglie di pagina e contesto del post).
     *
     * @param \stdClass $comment
     * @param \stdClass $page
     * @return array{0: ModerationResult, 1: \stdClass, 2: array<string,mixed>, 3: array<string,mixed>}
     */
    private function analyzeExisting(object $comment, object $page, string $text): array
    {
        $policy = DB::table('policies')->where('is_active', 1)->first();
        if (!$policy) {
            throw new \RuntimeException('nessuna policy attiva');
        }

        $socialUser = (array) DB::table('social_users')->find($comment->social_user_id);
        $accountMeta = [];
        $pid = (string) ($socialUser['platform_user_id'] ?? '');
        if ($pid !== '' && !str_starts_with($pid, 'unknown_')) {
            $accountMeta = $this->fetchAccountMeta($pid, $page->page_access_token);
        }
        $pageArr = (array) $page;

        // Tag aggiornati (il testo può essere cambiato); se Facebook non risponde valgono quelli salvati.
        $tags = $this->fetchTags((string) $comment->platform_comment_id, (string) $page->page_access_token, $text);
        if ($tags !== null && $this->hasTagsColumn()) {
            DB::table('comments')->where('id', $comment->id)->update(['message_tags' => TagMasker::encode($tags)]);
        }
        $tags ??= TagMasker::decode($comment->message_tags ?? null);

        $context = $this->buildCommentContext(
            TagMasker::mask($text, $tags), $socialUser, $accountMeta,
            $this->postContext->forPost($pageArr, (string) ($comment->platform_post_id ?? '')),
        );

        $reasonMaxWords = 40;
        try {
            $rmw = DB::table('app_settings')->where('key', 'reason_max_words')->value('value');
            if ($rmw !== null) $reasonMaxWords = max(10, (int) $rmw);
        } catch (\Throwable) {}

        [$pgHaiku, $pgSonnet] = $this->pageThresholdOverrides((int) $comment->page_id);
        $aiFeatures = $this->effectiveAiFeatures((int) $comment->page_id);
        $result = $this->claude->moderate(
            commentText:         $context,
            moderationPrompt:    $policy->moderation_prompt ?? '',
            reasonMaxWords:      $reasonMaxWords,
            haikuThreshold:      $pgHaiku,
            sonnetThreshold:     $pgSonnet,
            factCheckEnabled:    $aiFeatures['fact_check'],
            whataboutismEnabled: $aiFeatures['whataboutism'],
            editorialEnabled:    $aiFeatures['editorial'],
        );

        return [$result, $policy, $socialUser, $pageArr];
    }

    /**
     * Registra la nuova valutazione e ne applica l'esito (rianalisi dopo modifica o richiesta di un admin).
     * Un commento nascosto che ora passa viene ripristinato; approvato o in coda che ora non passa va
     * nascosto o in coda secondo l'impostazione. Con $newText (modifica dell'autore) le decisioni umane
     * sul testo precedente non contano: vale la pipeline di un commento nuovo. Senza (richiesta di un
     * admin sullo stesso testo) una decisione umana non viene mai ribaltata in automatico.
     *
     * @param \stdClass $comment
     * @param \stdClass $policy
     * @param array{enabled:bool, delay:int, approved:bool, queue:bool, action:string} $cfg
     * @param array<string,mixed> $socialUser
     * @param array<string,mixed> $pageArr
     */
    private function applyReanalysis(object $comment, string $status, ModerationResult $result, object $policy, array $cfg, string $note, array $socialUser, array $pageArr, bool $newText = false): string
    {
        $humanDecided = !$newText && $status !== 'escalated_human'
            && DB::table('moderation_log')->where('comment_id', $comment->id)->where('stage', 'human')->exists();
        $problem = $result->stage === 'human' || in_array($result->decision, ['hide', 'reportable'], true);
        if ($result->decision === 'reportable') {
            RetentionService::holdReport((int) $comment->id);
        }

        // Una modifica che diventa possibile reato va tra le Segnalazioni, come un commento nuovo.
        $newReport = $newText && in_array($status, ['approved', 'escalated_human'], true) && $result->decision === 'reportable';

        $action = match (true) {
            $newReport                                           => 'pending_human',
            $status === 'hidden'                                 => ($problem || $humanDecided) ? 'hidden' : 'approved',
            !$problem                                            => ($status === 'approved' ? 'approved' : 'pending_human'),
            $status === 'escalated_human'                        => 'pending_human',
            $humanDecided || $result->stage === 'human'          => 'pending_human',
            $cfg['action'] === 'queue'                           => 'pending_human',
            default                                              => 'hidden',
        };

        $logId = DB::table('moderation_log')->insertGetId([
            'comment_id'                => $comment->id,
            'stage'                     => $result->stage,
            'policy_id'                 => $policy->id,
            'ai_decision'               => $result->decision,
            'ai_confidence'             => $result->confidence,
            'ai_reason'                 => $result->reason,
            'ai_public_reason'          => $result->publicReason,
            'ai_categories'             => json_encode($result->categories),
            'ai_severity'               => $result->severity,
            'ai_model'                  => $result->model,
            'ai_latency_ms'             => $result->latencyMs,
            'ai_whataboutism_suggested' => $result->whataboutismSuggested ? 1 : 0,
            'ai_whataboutism_draft'     => $result->whataboutismDraft,
            'ai_whataboutism_confidence'=> $result->whataboutismConfidence > 0.0 ? $result->whataboutismConfidence : null,
            'human_note'                => $note,
            'final_action'              => $newReport ? 'hidden' : $action,
            'created_at'                => date('Y-m-d H:i:s'),
        ]);

        $this->closeOpenEscalations((int) $comment->id, (int) $logId, $newReport ? 'hidden' : $action);

        // Applica l'esito, senza ripetere risposte automatiche già date
        if ($status === 'hidden') {
            if ($action === 'approved') {
                if (!$this->isDevMode()) {
                    $this->meta->unhideComment($comment->platform_comment_id, $pageArr['page_access_token']);
                }
                DB::table('comments')->where('id', $comment->id)->update(['status' => 'approved', 'processed_at' => date('Y-m-d H:i:s')]);
                $this->applyRestoreSideEffects((int) $comment->id, (int) $comment->social_user_id);
                self::clearModified((int) $comment->id, forgetOriginal: true);
            }
        } elseif ($action === 'hidden') {
            $this->executeHide((int) $comment->id, $socialUser, $pageArr, $result, $logId, decidedBy: 'ai');
        } elseif ($action === 'pending_human' && ($status === 'approved' || $newReport)) {
            $this->escalateToHuman((int) $comment->id, $result, reportable: $result->decision === 'reportable', logId: $logId);
        }
        // approvato→approvato, coda→coda, nascosto→nascosto: solo la nuova valutazione nel registro

        $this->logger?->info("Comment #{$comment->id} rivalutato ({$note}): {$action}");
        return $action;
    }

    /** True se un admin può chiedere la rivalutazione manuale (licenza `edit_recheck` + toggle attivo). */
    public function reevaluateAvailable(): bool
    {
        return $this->editRecheckConfig()['enabled'];
    }

    /**
     * Rivaluta con l'AI un commento già in archivio (richiesta manuale di un admin).
     * Rilegge il testo da Facebook, rifà la pipeline completa e applica l'esito come per le modifiche.
     *
     * @return array{action: string, comment_id: int}
     */
    public function reevaluateComment(int $commentId): array
    {
        $cfg = $this->editRecheckConfig();
        if (!$cfg['enabled']) {
            throw new \DomainException('Rivalutazione non attiva (licenza o impostazione).');
        }
        $comment = DB::table('comments')->find($commentId);
        if (!$comment) {
            throw new \InvalidArgumentException('Commento non trovato.');
        }
        $status = (string) $comment->status;
        if (!in_array($status, ['approved', 'escalated_human', 'hidden'], true)) {
            throw new \DomainException('Questo commento non può essere rivalutato nello stato attuale.');
        }
        $page = DB::table('connected_pages')->find($comment->page_id);
        if (!$page) {
            throw new \InvalidArgumentException('Pagina non trovata.');
        }
        $edited = 'Commento nascosto e poi modificato: lo gestiscono la rianalisi automatica o la revisione dei modificati.';
        if ($status === 'hidden' && ($comment->previous_content ?? null) !== null) {
            throw new \DomainException($edited);
        }

        // Testo attuale su Facebook; se non è raggiungibile si usa quello archiviato
        $text = (string) $comment->content;
        try {
            $fresh = $this->meta->getComment($comment->platform_comment_id, $page->page_access_token);
            if (!empty($fresh['message'])) {
                $text = (string) $fresh['message'];
            }
        } catch (\Throwable) {}
        if ($status === 'hidden' && $text !== $comment->content && DB::schema()->hasColumn('comments', 'modified_at')
            && $this->markModified($comment, $text)['action'] === 'edit_awaits_review') {
            throw new \DomainException($edited);
        }
        if ($text !== $comment->content) {
            DB::table('comments')->where('id', $comment->id)->update(['content' => $text, 'content_hash' => hash('sha256', $text)]);
        }

        [$result, $policy, $socialUser, $pageArr] = $this->analyzeExisting($comment, $page, $text);
        DB::table('comments')->where('id', $comment->id)->update(['edit_recheck_at' => null, 'edit_baseline_hash' => null, 'edit_baseline_norm' => null]);
        $action = $this->applyReanalysis($comment, $status, $result, $policy, $cfg, 'Rivalutazione richiesta da un admin', $socialUser, $pageArr);

        return ['action' => $action, 'comment_id' => $commentId];
    }
}