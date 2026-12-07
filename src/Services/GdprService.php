<?php
// src/Services/GdprService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Supporto artt. 15/17/20 GDPR: ricerca, export e anonimizzazione dei dati
 * di un singolo utente social su richiesta dell'interessato (DSAR), evasa
 * manualmente dal Titolare tramite la dashboard admin.
 *
 * L'anonimizzazione riusa lo stesso schema di RetentionService::purge() —
 * placeholder sui campi PII, righe statistiche/di audit preservate — ma
 * applicato on-demand a un singolo social_user_id invece che per data di
 * cutoff. Le segnalazioni (RetentionService::REPORTABLE_STATUSES) NON vengono toccate: restano
 * con identità dell'autore e dati collegati fino alla loro scadenza (art. 17.3.b ed e).
 * Mai un DELETE fisico: coerente con la conservazione richiesta
 * per la gestione di appelli/contenziosi già aperti (vedi §7 privacy policy).
 * Idempotente: una seconda chiamata sullo stesso utente è un no-op.
 */
class GdprService
{
    private const ANON_PREFIX = 'anon_';

    /**
     * Cerca un utente social per ID interno, ID piattaforma (Facebook ID)
     * o token di appello ricevuto in un commento. Restituisce null se non trovato.
     *
     * @return \stdClass|null
     */
    public function findSocialUser(string $query): ?object
    {
        $query = trim($query);
        if ($query === '') return null;

        if (ctype_digit($query)) {
            $byId = DB::table('social_users')->find((int) $query);
            if ($byId) return $byId;
        }

        $byPlatform = DB::table('social_users')->where('platform_user_id', $query)->first();
        if ($byPlatform) return $byPlatform;

        $viaAppeal = DB::table('comments')->where('appeal_token', $query)->first();
        if ($viaAppeal) {
            return DB::table('social_users')->find($viaAppeal->social_user_id);
        }

        return null;
    }

    /**
     * Raccoglie tutti i dati collegati a un utente social per l'evasione
     * di una richiesta di accesso (art. 15) o portabilità (art. 20).
     *
     * @return array<string,mixed>|null
     */
    public function exportUserData(int $socialUserId): ?array
    {
        $user = DB::table('social_users')->find($socialUserId);
        if (!$user) return null;

        $comments = DB::table('comments')
            ->where('social_user_id', $socialUserId)
            ->orderByDesc('received_at')
            ->get()->map(fn($r) => (array) $r)->toArray();

        $banRecords = DB::table('ban_records')
            ->where('social_user_id', $socialUserId)
            ->orderByDesc('created_at')
            ->get()->map(fn($r) => (array) $r)->toArray();

        $appeals = DB::table('appeal_records')
            ->where('social_user_id', $socialUserId)
            ->orderByDesc('submitted_at')
            ->get()->map(fn($r) => (array) $r)->toArray();

        $commentIds = array_column($comments, 'id');
        $moderationLog = empty($commentIds) ? [] : DB::table('moderation_log')
            ->whereIn('comment_id', $commentIds)
            ->orderByDesc('created_at')
            ->get()->map(fn($r) => (array) $r)->toArray();

        try {
            $mentions = DB::table('mentions')
                ->where('social_user_id', $socialUserId)
                ->orderByDesc('mentioned_at')
                ->get()->map(fn($r) => (array) $r)->toArray();
        } catch (\Throwable) {
            $mentions = [];   // tabella non ancora migrata
        }

        $platformCommentIds = array_map('strval', array_column($comments, 'platform_comment_id'));

        return [
            'exported_at'    => date('c'),
            'social_user'    => (array) $user,
            'comments'       => $comments,
            'ban_records'    => $this->withoutOperators($banRecords),
            'appeal_records' => $this->withoutOperators($appeals),
            'moderation_log' => $this->withoutOperators($moderationLog),
            'mentions'       => $mentions,
            // Degli operatori (autori di note e azioni) non si esportano nomi né id: sono dati di terzi.
            'ai_training_notes' => $this->rows(fn() => DB::table('ai_training_notes')
                ->whereIn('comment_id', $commentIds)
                ->get(['comment_id', 'kind', 'note', 'comment_text', 'ai_decision', 'ai_categories', 'ai_reason', 'final_outcome', 'created_at'])),
            'audit_log'      => $this->rows(fn() => $this->auditRows($socialUserId)
                ->get(['created_at', 'action', 'comment_id', 'note', 'details'])),
            'gdpr_requests'  => $this->rows(fn() => DB::table('gdpr_audit_log')
                ->where('social_user_id', $socialUserId)
                ->get(['created_at', 'action'])),
            'webhook_events' => $this->webhookData((string) $user->platform_user_id, $platformCommentIds),
        ];
    }

    /**
     * @param array<mixed> $rows
     * @return array<mixed>
     */
    private function withoutOperators(array $rows): array
    {
        $operatorColumns = array_flip(['admin_user_id', 'reviewed_by', 'human_user_id']);
        return array_map(fn($row) => array_diff_key((array) $row, $operatorColumns), $rows);
    }

    /**
     * @param callable(): iterable<object> $query
     * @return list<array<string,mixed>>
     */
    private function rows(callable $query): array
    {
        try {
            $out = [];
            foreach ($query() as $row) {
                $out[] = (array) $row;
            }
            return $out;
        } catch (\Throwable) {
            return [];   // tabella non ancora migrata
        }
    }

    /**
     * Eventi webhook grezzi che citano l'utente: l'ID tra virgolette evita corrispondenze parziali.
     *
     * @param list<string> $platformCommentIds
     * @return list<object>
     */
    private function webhookEvents(string $platformUserId, array $platformCommentIds): array
    {
        $needles = [];
        foreach ([$platformUserId, ...$platformCommentIds] as $id) {
            // Gli ID già anonimizzati non compaiono in nessun payload.
            if ($id !== '' && !str_starts_with($id, self::ANON_PREFIX)) {
                $needles[] = '%"' . $id . '"%';
            }
        }
        $found = [];
        foreach (array_chunk($needles, 100) as $chunk) {
            // Il LIKE fa solo da prefiltro: poi si controlla chi ha scritto cosa.
            $rows = DB::table('webhook_events')
                ->where(function ($q) use ($chunk) {
                    foreach ($chunk as $needle) {
                        $q->orWhere('payload', 'like', $needle);
                    }
                })
                ->get(['id', 'payload', 'received_at']);
            foreach ($rows as $row) {
                if ($this->userValues((string) $row->payload, $platformUserId, $platformCommentIds) !== []) {
                    $found[(int) $row->id] = $row;
                }
            }
        }
        return array_values($found);
    }

    /**
     * Le sole parti di un payload che riguardano l'utente: scritte da lui o relative a un suo
     * commento. L'ID di una pagina collegata non vale come autore (comparirebbe in ogni evento)
     * e l'ID di un post non vale come commento (riguarderebbe chiunque vi abbia scritto).
     *
     * @param list<string> $platformCommentIds
     * @return list<array<mixed>>
     */
    private function userValues(string $payload, string $platformUserId, array $platformCommentIds): array
    {
        $data = json_decode($payload, true);
        if (!is_array($data)) return [];

        $isPage = DB::table('connected_pages')->where('page_id', $platformUserId)->exists();
        $out = [];
        foreach ($data['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value  = $change['value'] ?? [];
                $author = (string) ($value['from']['id'] ?? $value['sender_id'] ?? '');
                if (($author !== '' && !$isPage && $author === $platformUserId)
                    || in_array((string) ($value['comment_id'] ?? ''), $platformCommentIds, true)) {
                    $out[] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * Dai payload si estraggono solo le parti dell'utente: lo stesso evento può contenere
     * dati di altre persone.
     *
     * @param list<string> $platformCommentIds
     * @return list<array{received_at: mixed, data: mixed}>
     */
    private function webhookData(string $platformUserId, array $platformCommentIds): array
    {
        $out = [];
        foreach ($this->webhookEvents($platformUserId, $platformCommentIds) as $event) {
            $event = (array) $event;
            foreach ($this->userValues((string) $event['payload'], $platformUserId, $platformCommentIds) as $value) {
                $out[] = ['received_at' => $event['received_at'], 'data' => $value];
            }
        }
        return $out;
    }

    /**
     * Anonimizza irreversibilmente i dati identificativi di un utente social
     * (art. 17 — diritto alla cancellazione). Stessa logica di RetentionService:
     * placeholder sui campi PII, righe conservate per continuità statistica
     * e per eventuali appelli/contenziosi già aperti.
     *
     * Si svuotano anche le copie: eventi webhook, note di training AI, motivi dei ban,
     * impronte del testo e termini di ricerca nel registro delle richieste.
     * Le menzioni (sola lettura, nessun valore statistico) vengono invece eliminate.
     *
     * @return array<string,int>
     */
    public function anonymiseUser(int $socialUserId): array
    {
        return DB::connection()->transaction(function () use ($socialUserId): array {
            // Gli identificativi vanno letti PRIMA di sostituirli con i segnaposto.
            $platformUserId = (string) DB::table('social_users')->where('id', $socialUserId)->value('platform_user_id');
            if ($platformUserId === '') {
                // Riga storica senza identificativo: raccoglie commenti di persone diverse.
                throw new \DomainException('Questa scheda non ha un ID Facebook e può riunire più persone: va gestita a mano.');
            }
            $reportable = RetentionService::reportableIds(true);
            $commentIds = [];              // cancellabili
            $platformCommentIds = [];
            $kept = 0;                     // segnalazioni da conservare
            foreach (DB::table('comments')->where('social_user_id', $socialUserId)->get(['id', 'platform_comment_id']) as $c) {
                if (in_array((int) $c->id, $reportable, true)) {
                    $kept++;
                    continue;
                }
                $commentIds[]         = (int) $c->id;
                $platformCommentIds[] = (string) $c->platform_comment_id;
            }

            return [
                'retained_reportable' => $kept,
                'webhook_events' => $this->blankWebhookEvents($platformUserId, $platformCommentIds),
                'ai_training'    => $this->deleteTrainingData($commentIds),
                // Con una segnalazione conservata servono ancora chi è l'autore e perché fu bannato.
                'ban_records'    => $kept > 0 ? 0 : DB::table('ban_records')->where('social_user_id', $socialUserId)
                    ->whereNotNull('reason')->update(['reason' => null]),
                'gdpr_audit_log' => $this->clearSearchTerms($socialUserId),
                'comments'       => $this->anonymiseComments($commentIds),
                'text_hashes'    => $this->clearTextHashes($commentIds),
                'social_users'   => $kept > 0 ? 0 : $this->anonymiseSocialUser($socialUserId),
                'moderation_log' => $this->anonymiseModerationLog($commentIds),
                'appeal_records' => $this->anonymiseAppealRecords($socialUserId, $commentIds, $kept > 0),
                'audit_log'      => $this->anonymiseAuditLog($socialUserId, $reportable, $kept > 0 ? $commentIds : null),
                'mentions'       => $this->deleteMentions($socialUserId),
            ];
        });
    }

    /**
     * Un evento può raccogliere più commenti, anche di persone diverse: se ne contiene uno
     * segnalato, di chiunque sia, resta.
     *
     * @param list<string> $platformCommentIds
     */
    private function blankWebhookEvents(string $platformUserId, array $platformCommentIds): int
    {
        $held = array_map('strval', DB::table('comments')
            ->whereIn('id', RetentionService::reportableIds(true))->pluck('platform_comment_id')->all());
        $ids = [];
        foreach ($this->webhookEvents($platformUserId, $platformCommentIds) as $event) {
            $event = (array) $event;
            $data = json_decode((string) $event['payload'], true);
            foreach (is_array($data) ? ($data['entry'] ?? []) : [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    if (in_array((string) ($change['value']['comment_id'] ?? ''), $held, true)) continue 3;
                }
            }
            $ids[] = (int) $event['id'];
        }
        if ($ids === []) return 0;

        return DB::table('webhook_events')->whereIn('id', $ids)
            ->update(['payload' => '{}', 'error' => null, 'debug' => null]);
    }

    /**
     * Note di training sui commenti dell'utente (copiano il testo) e sintesi delle sessioni
     * che le contenevano, perché può citare i casi.
     *
     * @param list<int> $commentIds
     */
    private function deleteTrainingData(array $commentIds): int
    {
        if ($commentIds === [] || !DB::schema()->hasTable('ai_training_notes')) return 0;

        $sessions = DB::table('ai_training_notes')->whereIn('comment_id', $commentIds)->pluck('session_id')->unique()->all();
        if ($sessions !== []) {
            DB::table('ai_training_sessions')->whereIn('id', $sessions)->update(['summary' => null]);
        }
        return DB::table('ai_training_notes')->whereIn('comment_id', $commentIds)->delete();
    }

    /** La ricerca può essere stata fatta per ID Facebook o token di appello: il termine non si conserva. */
    private function clearSearchTerms(int $socialUserId): int
    {
        return DB::table('gdpr_audit_log')->where('social_user_id', $socialUserId)
            ->where('action', 'search')->whereNotNull('reason')->update(['reason' => null]);
    }

    /**
     * Le impronte SHA-256 permettono di riconoscere un testo noto: si sostituiscono.
     *
     * @param list<int> $commentIds
     */
    private function clearTextHashes(array $commentIds): int
    {
        $hasEditColumns = DB::schema()->hasColumn('comments', 'edit_baseline_hash');
        foreach ($commentIds as $id) {
            $update = ['content_hash' => hash('sha256', self::ANON_PREFIX . $id)];
            if ($hasEditColumns) {
                $update += ['edit_baseline_hash' => null, 'edit_baseline_norm' => null, 'edit_recheck_at' => null];
            }
            DB::table('comments')->where('id', $id)->update($update);
            ModerationService::clearModified($id, forgetOriginal: true);
        }
        return count($commentIds);
    }

    private function deleteMentions(int $socialUserId): int
    {
        try {
            return (int) DB::table('mentions')->where('social_user_id', $socialUserId)->delete();
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    /** Righe di audit sull'utente o sui suoi commenti (alcune azioni registrano solo il commento). */
    private function auditRows(int $socialUserId): \Illuminate\Database\Query\Builder
    {
        return DB::table('audit_log')->where(function ($q) use ($socialUserId) {
            $q->where('social_user_id', $socialUserId)
              ->orWhereIn('comment_id', function ($sub) use ($socialUserId) {
                  $sub->select('id')->from('comments')->where('social_user_id', $socialUserId);
              });
        });
    }

    /** Audit: restano chi/cosa/quando; note e dettagli (possono contenere testo dell'utente) vengono svuotati.
     *  @param list<int> $reportableIds
     *  @param list<int>|null $onlyComments con segnalazioni conservate si svuotano solo le righe sugli altri commenti */
    private function anonymiseAuditLog(int $socialUserId, array $reportableIds, ?array $onlyComments): int
    {
        try {
            return (int) $this->auditRows($socialUserId)
                ->where(fn($q) => $q->whereNull('comment_id')->orWhereNotIn('comment_id', $reportableIds))
                ->when($onlyComments !== null, fn($q) => $q->whereIn('comment_id', $onlyComments))
                ->update(['note' => null, 'details' => null]);
        } catch (\Throwable) {
            return 0;   // tabella non ancora migrata
        }
    }

    /** @param list<int> $commentIds */
    private function anonymiseComments(array $commentIds): int
    {
        $rows = DB::table('comments')
            ->whereIn('id', $commentIds)
            ->where('content', '!=', RetentionService::ANON_PLACEHOLDER)
            ->select('id')->get();

        foreach ($rows as $row) {
            DB::table('comments')->where('id', $row->id)->update([
                'content'             => RetentionService::ANON_PLACEHOLDER,
                'platform_comment_id' => self::ANON_PREFIX . 'c_' . $row->id,
                'appeal_token'        => null,
            ]);
        }
        return $rows->count();
    }

    private function anonymiseSocialUser(int $socialUserId): int
    {
        $user = DB::table('social_users')->where('id', $socialUserId)
            ->where(function ($q) {
                $q->where('display_name', '!=', RetentionService::ANON_PLACEHOLDER)
                  ->orWhereNull('display_name');
            })
            ->first();
        if (!$user) return 0;

        DB::table('social_users')->where('id', $socialUserId)->update([
            'display_name'     => RetentionService::ANON_PLACEHOLDER,
            'profile_url'      => null,
            'platform_user_id' => self::ANON_PREFIX . 'u_' . $socialUserId,
            'notes'            => null,
        ]);
        return 1;
    }

    /** @param list<int> $commentIds */
    private function anonymiseModerationLog(array $commentIds): int
    {
        if ($commentIds === []) return 0;

        return DB::table('moderation_log')
            ->whereIn('comment_id', $commentIds)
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

    /** @param list<int> $commentIds */
    private function anonymiseAppealRecords(int $socialUserId, array $commentIds, bool $hasKept): int
    {
        return DB::table('appeal_records')
            ->where('social_user_id', $socialUserId)
            ->when($hasKept, fn($q) => $q->whereIn('comment_id', $commentIds))
            ->where(function ($q) {
                $q->whereNotNull('appeal_text')->orWhereNotNull('reviewer_note');
            })
            ->update([
                'appeal_text'   => null,
                'reviewer_note' => null,
            ]);
    }

    /**
     * Registra un'azione nel registro delle richieste GDPR (accountability art. 5.2).
     *
     * @param array<string,mixed> $details
     */
    public function logAction(string $action, ?int $socialUserId, int $adminUserId, string $reason, array $details = []): void
    {
        DB::table('gdpr_audit_log')->insert([
            'action'         => $action,
            'social_user_id' => $socialUserId,
            'admin_user_id'  => $adminUserId,
            'reason'         => $reason !== '' ? $reason : null,
            'details'        => !empty($details) ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    public function getAuditLog(int $limit = 100): array
    {
        return DB::table('gdpr_audit_log as g')
            ->leftJoin('admin_users as a', 'a.id', '=', 'g.admin_user_id')
            ->select(['g.*', 'a.name as admin_name'])
            ->orderByDesc('g.created_at')
            ->limit($limit)
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();
    }
}
