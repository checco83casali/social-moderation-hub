<?php
// src/Services/RetentionService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * GDPR data-retention anonymisation.
 *
 * Tre finestre, lette da `app_settings` (vedi windows()):
 *   - `data_retention_days`       → generale: commenti approvati, webhook, identità di chi
 *     non ha commenti nascosti o violazioni, menzioni, note di training;
 *   - `violation_retention_days`  → commenti nascosti, rimossi o in revisione, loro log e
 *     ricorsi, identità degli autori, audit; 0 = come la generale;
 *   - `reportable_retention_days` → segnalazioni (REPORTABLE_STATUSES), contate dall'ultima
 *     decisione; mai più breve della precedente; assente = 180, 0 = come la precedente.
 * Una finestra disattivata (0 dopo l'eredità) non cancella nulla del suo gruppo. Finché una
 * segnalazione è conservata, restano anche identità dell'autore, motivi dei ban e audit.
 *
 * The violation-count itself (an integer, no PII) is never anonymised or
 * deleted by either window — it is a statistical/audit column, like AI
 * decisions and severities.
 *
 * Anonymisation = PII columns are emptied / replaced with placeholders.
 * Statistical / audit columns (AI decision, severity, timestamps, ban counts)
 * are preserved so dashboards and learning data keep working.
 *
 * Idempotent: a second run on the same data is a no-op (rows already
 * anonymised are filtered out by content checks).
 *
 * Run from CLI via bin/retention-purge.php (cron). Never from a web request.
 */
class RetentionService
{
    public const ANON_PLACEHOLDER = '[anonymised]';

    /** Possibili illeciti penali: conservazione più lunga e niente cancellazione su richiesta. */
    public const REPORTABLE_STATUSES = ['hidden_reportable', 'escalated_reportable', 'reported_legal'];

    /** Commenti nascosti, rimossi o ancora in revisione: finestra "violazioni". */
    public const EXTENDED_STATUSES = [
        'hidden', 'removed', 'appeal_pending', 'escalated_human', 'escalated_sonnet', 'pending',
    ];

    public const DEFAULT_REPORTABLE_DAYS = 180;

    /** Marker used in UNIQUE columns where we need a non-null but anonymous value. */
    private const ANON_PREFIX = 'anon_';

    /**
     * Run the purge.
     *
     * @return array{skipped: true, reason: string, started_at: string}|array{
     *     skipped: false,
     *     retention_days: int,
     *     violation_retention_days: int,
     *     reportable_retention_days: int,
     *     cutoff: ?string,
     *     violation_cutoff: ?string,
     *     anonymised: array<string,int>,
     *     started_at: string,
     *     finished_at: string,
     *     duration_ms: int,
     * }
     */
    public function purge(): array
    {
        $startedAt = microtime(true);
        $startedAtStr = date('Y-m-d H:i:s', (int) $startedAt);

        ['general' => $days, 'violation' => $violationDays, 'reportable' => $reportableDays] = self::windows();

        if ($days <= 0 && $violationDays <= 0) {
            return [
                'skipped'    => true,
                'reason'     => 'data_retention_days and violation_retention_days are both 0 (disabled)',
                'started_at' => $startedAtStr,
            ];
        }

        $before = fn(int $n): ?string => $n > 0 ? date('Y-m-d H:i:s', (int) strtotime("-{$n} days")) : null;
        $cutoff           = $before($days);
        $violationCutoff  = $before($violationDays);
        $reportableCutoff = $before($reportableDays);
        $windows = ['general' => $cutoff, 'extended' => $violationCutoff, 'reportable' => $reportableCutoff];

        $counts = [
            // Commenti, log e ricorsi: ogni gruppo con la sua finestra.
            'comments'        => $this->eachWindow($windows, $this->anonymiseComments(...)),
            'moderation_log'  => $this->eachWindow($windows, $this->anonymiseModerationLog(...)),
            'appeal_records'  => $this->eachWindow($windows, $this->anonymiseAppealRecords(...)),
            // Dopo i commenti: l'autore di una segnalazione scaduta torna anonimizzabile.
            'social_users'    => $this->anonymiseSocialUsers($cutoff, $violationCutoff),
            'webhook_events'  => $cutoff !== null ? $this->anonymiseWebhookEvents($cutoff) : 0,
            // Righe anonimizzate prima di questa versione: conservavano l'impronta del testo.
            'old_hashes'      => $this->clearOldHashes(),
            // Motivi dei ban (possono essere testo libero del moderatore): finestra delle violazioni.
            'ban_records'     => $violationCutoff !== null
                ? DB::table('ban_records')->where('created_at', '<', $violationCutoff)->whereNotNull('reason')
                    ->whereNotIn('social_user_id', $this->protectedUserIds())->update(['reason' => null])
                : 0,
            // Audit: stessa finestra delle violazioni; scaduta quella, le righe vengono ELIMINATE.
            'audit_log'       => $violationCutoff !== null ? $this->purgeAuditLog($violationCutoff) : 0,
            // Riassunti dei post (contesto per l'AI): eliminati con la finestra generale.
            'post_contexts'   => $cutoff !== null ? $this->purgePostContexts($cutoff) : 0,
            // Inizio dei post mostrato in coda: eliminato con la finestra generale, se nessun commento del post è ancora in revisione.
            'post_excerpts'   => $cutoff !== null ? $this->purgePostExcerpts($cutoff) : 0,
            // Note di addestramento AI e relative sessioni: eliminate con la finestra generale.
            'ai_training'     => $cutoff !== null ? $this->purgeAiTraining($cutoff) : 0,
            // Menzioni su post di altre pagine: eliminate con la finestra generale.
            'mentions'        => $cutoff !== null ? $this->purgeMentions($cutoff) : 0,
        ];

        $finishedAt = microtime(true);
        $result = [
            'skipped'                  => false,
            'retention_days'           => $days,
            'violation_retention_days' => $violationDays,
            'reportable_retention_days' => $reportableDays,
            'cutoff'                   => $cutoff,
            'violation_cutoff'         => $violationCutoff,
            'anonymised'               => $counts,
            'started_at'               => $startedAtStr,
            'finished_at'              => date('Y-m-d H:i:s', (int) $finishedAt),
            'duration_ms'              => (int) (($finishedAt - $startedAt) * 1000),
        ];

        $this->recordRun($result);
        return $result;
    }

    // ──────────────────────────────────────────────────────────────────
    // Per-table anonymisation
    // ──────────────────────────────────────────────────────────────────

    /**
     * Giorni effettivi delle tre finestre (0 = disattivata).
     *
     * @return array{general: int, violation: int, reportable: int}
     */
    public static function windows(): array
    {
        $settings = DB::table('app_settings')
            ->whereIn('key', ['data_retention_days', 'violation_retention_days', 'reportable_retention_days'])
            ->pluck('value', 'key');

        $general    = max(0, (int) ($settings['data_retention_days'] ?? 0));
        $violation  = (int) ($settings['violation_retention_days'] ?? 0);
        $violation  = $violation > 0 ? $violation : $general;
        $reportable = (int) ($settings['reportable_retention_days'] ?? self::DEFAULT_REPORTABLE_DAYS);
        // Mai più breve delle violazioni; se quelle sono conservate per sempre, anche queste.
        $reportable = $violation > 0 ? max($violation, $reportable) : 0;

        return ['general' => $general, 'violation' => $violation, 'reportable' => $reportable];
    }

    /**
     * ID dei commenti segnalati, compresi quelli con un ricorso aperto contro una segnalazione.
     * Con $onlyKept restano quelli non ancora anonimizzati. Si restituisce un elenco e non una
     * sottoquery: MySQL non permette di aggiornare una tabella leggendola nella stessa istruzione.
     *
     * @return list<int>
     */
    public static function reportableIds(bool $onlyKept = false): array
    {
        $hasPrevious = DB::schema()->hasColumn('appeal_records', 'previous_status');
        $hasHold = self::hasHold();
        $query = DB::table('comments')->where(function ($q) use ($hasPrevious, $hasHold) {
            $q->whereIn('status', self::REPORTABLE_STATUSES);
            if ($hasHold) {
                $q->orWhereNotNull('reportable_at');
            }
            if ($hasPrevious) {
                $q->orWhere(function ($appealed) {
                    $appealed->where('status', 'appeal_pending')->whereIn('id', function ($sub) {
                        $sub->select('comment_id')->from('appeal_records')->whereIn('previous_status', self::REPORTABLE_STATUSES);
                    });
                });
            }
        });
        if ($onlyKept) {
            $query->where('content', '!=', self::ANON_PLACEHOLDER);
        }
        return array_values(array_map('intval', $query->pluck('id')->all()));
    }

    /**
     * Fissa la protezione su un commento segnalato, con il testo di quel momento. Va chiamato prima
     * di ogni operazione che può cambiare testo o stato. Non cambia nulla nella moderazione.
     */
    public static function holdReport(int $commentId): void
    {
        if (!self::hasHold()) return;
        DB::table('comments')->where('id', $commentId)->whereNull('reportable_at')
            ->where('content', '!=', self::ANON_PLACEHOLDER)
            ->update(['reportable_at' => date('Y-m-d H:i:s'), 'reportable_content' => DB::raw('content')]);
    }

    /** Come holdReport, ma solo se il commento è già una segnalazione. */
    public static function holdIfReportable(int $commentId): void
    {
        if (in_array($commentId, self::reportableIds(), true)) {
            self::holdReport($commentId);
        }
    }

    /** Solo per la decisione di un moderatore che il contenuto è lecito. */
    public static function releaseReport(int $commentId): void
    {
        if (!self::hasHold()) return;
        DB::table('comments')->where('id', $commentId)->update(['reportable_at' => null, 'reportable_content' => null]);
    }

    private static function hasHold(): bool
    {
        return DB::schema()->hasColumn('comments', 'reportable_at');
    }

    /** @return list<int> autori di segnalazioni ancora conservate */
    private function protectedUserIds(): array
    {
        return array_values(array_map('intval', DB::table('comments')
            ->whereIn('id', self::reportableIds(true))
            ->whereNotNull('social_user_id')
            ->pluck('social_user_id')->unique()->all()));
    }

    /**
     * Applica $fn a ogni gruppo di commenti con la sua soglia; una soglia null lascia intatto il gruppo.
     *
     * @param array<string,?string> $windows
     * @param callable(string, string): int $fn
     */
    private function eachWindow(array $windows, callable $fn): int
    {
        $count = 0;
        foreach ($windows as $group => $cutoff) {
            $count += $cutoff !== null ? $fn($cutoff, $group) : 0;
        }
        return $count;
    }

    /** Query sui commenti del gruppo: 'general', 'extended' o 'reportable'. */
    private function commentsOf(string $group): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('comments');
        $this->restrictTo($query, $group, self::reportableIds());
        return $query;
    }

    /** @param list<int> $reportable */
    private function restrictTo(\Illuminate\Database\Query\Builder $query, string $group, array $reportable): void
    {
        if ($group === 'reportable') {
            $query->whereIn('id', $reportable);
            return;
        }
        $query->whereNotIn('id', $reportable);
        $group === 'extended'
            ? $query->whereIn('status', self::EXTENDED_STATUSES)
            : $query->whereNotIn('status', self::EXTENDED_STATUSES);
    }

    /**
     * Commenti del gruppo, per le tabelle collegate. Per general ed extended è una sottoquery (un
     * elenco di id supererebbe il limite di parametri di MySQL); per le segnalazioni, poche, un
     * elenco, e conta la data dell'ultima decisione sul commento.
     *
     * @return list<int>|\Closure(\Illuminate\Database\Query\Builder): void
     */
    private function commentIds(string $group, string $cutoff): array|\Closure
    {
        if ($group === 'reportable') {
            $ids = $this->commentsOf($group)->whereRaw('COALESCE(processed_at, received_at) < ?', [$cutoff])->pluck('id')->all();
            return array_values(array_map('intval', $ids));
        }
        $reportable = self::reportableIds();
        return function (\Illuminate\Database\Query\Builder $query) use ($group, $reportable): void {
            $query->select('id')->from('comments');
            $this->restrictTo($query, $group, $reportable);
        };
    }

    private function anonymiseComments(string $cutoff, string $group): int
    {
        $query = $this->commentsOf($group)->where('content', '!=', self::ANON_PLACEHOLDER);
        $group === 'reportable'
            ? $query->whereRaw('COALESCE(processed_at, received_at) < ?', [$cutoff])
            : $query->where('received_at', '<', $cutoff);
        $rows = $query->select('id')->get();

        $count = 0;
        foreach ($rows as $row) {
            DB::table('comments')->where('id', $row->id)->update([
                'content'             => self::ANON_PLACEHOLDER,
                'platform_comment_id' => self::ANON_PREFIX . 'c_' . $row->id,
                'appeal_token'        => null,
                // L'impronta del testo permetterebbe di riconoscere un commento noto.
                'content_hash'        => hash('sha256', self::ANON_PREFIX . $row->id),
            ]);
            if (self::hasHold()) {
                DB::table('comments')->where('id', $row->id)->update(['reportable_content' => null]);
            }
            ModerationService::clearModified((int) $row->id, forgetOriginal: true);
            if (DB::schema()->hasColumn('comments', 'edit_baseline_hash')) {
                DB::table('comments')->where('id', $row->id)
                    ->update(['edit_baseline_hash' => null, 'edit_baseline_norm' => null, 'edit_recheck_at' => null]);
            }
            $count++;
        }
        return $count;
    }

    /**
     * Anonymises social_users identity fields, using a different cutoff for
     * users with a recorded violation/ban vs. users with none — see the
     * class docblock. Either cutoff may be null, meaning that group is left
     * untouched (its window is disabled).
     */
    private function anonymiseSocialUsers(?string $generalCutoff, ?string $violationCutoff): int
    {
        $count = 0;
        if ($generalCutoff !== null) {
            $count += $this->anonymiseSocialUsersBatch($generalCutoff, hasViolation: false);
        }
        if ($violationCutoff !== null) {
            $count += $this->anonymiseSocialUsersBatch($violationCutoff, hasViolation: true);
        }
        return $count;
    }

    private function anonymiseSocialUsersBatch(string $cutoff, bool $hasViolation): int
    {
        $hasBanRecord = function ($query) {
            $query->select(DB::raw(1))
                ->from('ban_records')
                ->whereColumn('ban_records.social_user_id', 'social_users.id');
        };
        // Chi ha un commento nascosto/rimosso è un utente "con violazioni" anche se il
        // contatore non è salito (es. auto-hide AI in attesa di revisione legale).
        $hasViolatingComment = function ($query) {
            $query->select(DB::raw(1))
                ->from('comments')
                ->whereColumn('comments.social_user_id', 'social_users.id')
                ->whereIn('comments.status', [...self::EXTENDED_STATUSES, ...self::REPORTABLE_STATUSES]);
        };

        // Use updated_at so that users still active (recent ban/violation)
        // are kept fully identified.
        $rows = DB::table('social_users')
            ->where('updated_at', '<', $cutoff)
            ->whereNotIn('id', $this->protectedUserIds())
            ->where(function ($q) {
                $q->where('display_name', '!=', self::ANON_PLACEHOLDER)
                  ->orWhereNull('display_name');
            })
            ->where(function ($q) use ($hasViolation, $hasBanRecord, $hasViolatingComment) {
                if ($hasViolation) {
                    $q->where('violation_count', '>', 0)->orWhereExists($hasBanRecord)->orWhereExists($hasViolatingComment);
                } else {
                    $q->where(function ($q2) {
                        $q2->where('violation_count', '<=', 0)->orWhereNull('violation_count');
                    })->whereNotExists($hasBanRecord)->whereNotExists($hasViolatingComment);
                }
            })
            ->select('id')
            ->get();

        $count = 0;
        foreach ($rows as $row) {
            DB::table('social_users')->where('id', $row->id)->update([
                'display_name'     => self::ANON_PLACEHOLDER,
                'profile_url'      => null,
                'platform_user_id' => self::ANON_PREFIX . 'u_' . $row->id,
                'notes'            => null,
            ]);
            $count++;
        }
        return $count;
    }

    private function anonymiseModerationLog(string $cutoff, string $group): int
    {
        // Keep AI decision, categories, severity, latency, model, final_action,
        // confidence — these are statistically useful and contain no PII.
        // Strip the free-text fields that may quote the original comment or
        // contain moderator notes.
        return DB::table('moderation_log')
            ->when($group !== 'reportable', fn($q) => $q->where('created_at', '<', $cutoff))
            ->whereIn('comment_id', $this->commentIds($group, $cutoff))
            ->where(function ($q) {
                $q->whereNotNull('ai_reason')
                  ->orWhereNotNull('ai_public_reason')
                  ->orWhereNotNull('ai_fact_check_draft')
                  ->orWhereNotNull('ai_fact_check_sources')
                  ->orWhereNotNull('ai_whataboutism_draft')
                  ->orWhereNotNull('human_note')
                  ->orWhereNotNull('removal_reply_text')
                  ->orWhereNotNull('appeal_text');
            })
            ->update([
                'ai_reason'             => null,
                'ai_public_reason'      => null,
                'ai_fact_check_draft'   => null,
                'ai_fact_check_sources' => null,
                'ai_whataboutism_draft' => null,
                'human_note'            => null,
                'removal_reply_text'    => null,
                'appeal_text'           => null,
            ]);
    }

    private function anonymiseAppealRecords(string $cutoff, string $group): int
    {
        return DB::table('appeal_records')
            ->when($group !== 'reportable', fn($q) => $q->where('submitted_at', '<', $cutoff))
            ->whereIn('comment_id', $this->commentIds($group, $cutoff))
            ->where(function ($q) {
                $q->whereNotNull('appeal_text')
                  ->orWhereNotNull('reviewer_note');
            })
            ->update([
                'appeal_text'   => null,
                'reviewer_note' => null,
            ]);
    }

    private function clearOldHashes(): int
    {
        $count = 0;
        foreach (DB::table('comments')->where('content', self::ANON_PLACEHOLDER)->get(['id', 'content_hash']) as $row) {
            $hash = hash('sha256', self::ANON_PREFIX . $row->id);
            if ($row->content_hash !== $hash) {
                DB::table('comments')->where('id', $row->id)->update(['content_hash' => $hash]);
                $count++;
            }
        }
        return $count;
    }

    /** Elimina le righe del registro di audit più vecchie della finestra di conservazione. */
    private function purgeAuditLog(string $cutoff): int
    {
        try {
            // Le righe sulle segnalazioni ancora conservate restano.
            return (int) DB::table('audit_log')->where('created_at', '<', $cutoff)
                ->where(fn($q) => $q->whereNull('comment_id')->orWhereNotIn('comment_id', self::reportableIds(true)))
                // Anche le azioni sull'autore (es. ban manuale) servono finché la segnalazione resta.
                ->where(fn($q) => $q->whereNull('social_user_id')->orWhereNotIn('social_user_id', $this->protectedUserIds()))
                ->delete();
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    /** Elimina note e sessioni di training AI più vecchie della finestra di conservazione. */
    private function purgeAiTraining(string $cutoff): int
    {
        try {
            $n = (int) DB::table('ai_training_notes')->where('created_at', '<', $cutoff)->delete();
            // Sessioni chiuse da prima della soglia: il riassunto può citare casi reali.
            DB::table('ai_training_sessions')->where('status', '!=', 'active')->where('started_at', '<', $cutoff)->delete();
            return $n;
        } catch (\Throwable) {
            return 0;   // tabelle non ancora migrate
        }
    }

    /** Elimina le menzioni su post di altre pagine più vecchie della finestra di conservazione. */
    private function purgeMentions(string $cutoff): int
    {
        try {
            return (int) DB::table('mentions')->where('received_at', '<', $cutoff)->delete();
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    /** Elimina i riassunti dei post non più aggiornati entro la finestra di conservazione. */
    private function purgePostContexts(string $cutoff): int
    {
        try {
            return (int) DB::table('post_contexts')->where('updated_at', '<', $cutoff)->delete();
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    /** Elimina gli estratti dei post non aggiornati entro la finestra e senza commenti ancora in revisione. */
    private function purgePostExcerpts(string $cutoff): int
    {
        try {
            return (int) DB::table('post_excerpts')
                ->where('updated_at', '<', $cutoff)
                ->whereNotIn('platform_post_id', DB::table('comments')
                    ->whereIn('status', ['escalated_human', 'escalated_reportable', 'appeal_pending'])
                    ->select('platform_post_id'))
                ->delete();
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    private function anonymiseWebhookEvents(string $cutoff): int
    {
        // Webhook payload contains the raw FB JSON (commenter id, name, message).
        // We zero it and keep only the routing metadata (page_id, event_type,
        // processed flag, timestamp) so debugging stats remain meaningful.
        return DB::table('webhook_events')
            ->where('received_at', '<', $cutoff)
            ->where('payload', '!=', '{}')
            ->update([
                'payload' => '{}',
                'error'   => null,
                'debug'   => null, // IP, header e esito del debug webhook
            ]);
    }

    // ──────────────────────────────────────────────────────────────────
    // Run-history bookkeeping
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $result
     */
    private function recordRun(array $result): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'last_retention_run'],
            [
                'value'      => json_encode($result, JSON_UNESCAPED_UNICODE),
                'updated_at' => date('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * Returns the parsed `last_retention_run` row, or null if it has never run.
     *
     * @return array<string,mixed>
     */
    public function lastRun(): ?array
    {
        $raw = DB::table('app_settings')
            ->where('key', 'last_retention_run')
            ->value('value');

        if (!$raw) return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}
