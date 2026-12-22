<?php
// src/Controllers/ModerationController.php
declare(strict_types=1);

namespace ModerationHub\Controllers;

use ModerationHub\Services\AiTrainingService;
use ModerationHub\Services\AppUrl;
use ModerationHub\Services\Csv;
use ModerationHub\Services\ModerationService;
use ModerationHub\Services\PostExcerptService;
use ModerationHub\Services\BanService;
use ModerationHub\Services\MetaGraphService;
use ModerationHub\Services\LicenseService;
use ModerationHub\Services\RetentionService;
use ModerationHub\Services\TagMasker;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ModerationHub\Services\AuditService;
use Slim\Psr7\Response;

/**
 * REST endpoints for the moderation dashboard:
 *   - Human review queue
 *   - Apply human decisions
 *   - Ban management
 *   - Stats
 */
class ModerationController
{
    public function __construct(
        private readonly ModerationService $moderation,
        private readonly BanService        $ban,
        private readonly MetaGraphService  $meta,
        private readonly LicenseService    $license,
        private readonly AiTrainingService $training,
        private readonly PostExcerptService $postExcerpt,
    ) {}

    // ── GET /api/queue  ─────────────────────────────────────────────
    /** Returns comments awaiting human review (uncertain AI decisions only). */
    public function queue(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 25), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        // Only truly uncertain comments — reportable go to /queue/reportable
        $total = DB::table('comments')->where('status', 'escalated_human')->count();

        $items = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->where('c.status', 'escalated_human')
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.platform_comment_id', 'c.status', 'c.is_dev',
                'su.id as social_user_id', 'su.violation_count', 'su.ban_status',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.stage as ai_stage', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_public_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.ai_fact_check_draft', 'ml.ai_fact_check_sources',
                'ml.ai_fact_check_confidence', 'ml.ai_fact_check_suggested',
                'ml.ai_whataboutism_suggested', 'ml.ai_whataboutism_draft',
                'ml.ai_whataboutism_confidence',
                'ml.ai_editorial_category',
                'c.platform_post_id',
            ])
            ->orderByDesc('c.received_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories']        = json_decode($arr['ai_categories'] ?? '[]', true);
                $arr['ai_fact_check_sources'] = json_decode($arr['ai_fact_check_sources'] ?? '[]', true);
                $arr['is_reportable']         = false;
                return $arr;
            })
            ->toArray();

        $items = $this->withPostContext($items);
        $items = $this->postExcerpt->attach($items, fill: true);

        return $this->json($response, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'items'    => $items,
        ]);
    }

    /**
     * Aggiunge a ogni commento il riassunto del suo post (feature Pro `post_context`), se
     * esiste, come `post_context`. Mai bloccante: senza tabella o senza riassunti → invariato.
     *
     * @param  array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    private function withPostContext(array $items): array
    {
        $ids = array_values(array_unique(array_filter(array_column($items, 'platform_post_id'))));
        if ($ids === []) return $items;
        try {
            $summaries = DB::table('post_contexts')
                ->whereIn('platform_post_id', $ids)
                ->where('status', 'ready')
                ->pluck('summary', 'platform_post_id')
                ->all();
        } catch (\Throwable) {
            return $items;
        }
        foreach ($items as &$it) {
            $it['post_context'] = $summaries[$it['platform_post_id'] ?? ''] ?? null;
        }
        return $items;
    }

    // ── GET /api/queue/modified?area=queue|reportable  ───────────────
    /** Commenti nascosti e poi modificati dall'autore, in attesa di un moderatore. */
    public function modifiedQueue(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $area = ($request->getQueryParams()['area'] ?? '') === 'reportable' ? 'reportable' : 'queue';
        if ($area === 'reportable' && !$this->license->hasFeature('reportable_queue')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'reportable_queue'], 403);
        }

        $staff = $this->isStaff($request->getAttribute('auth_user'));
        if ($area === 'reportable' && !$staff) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }

        $total = $this->modifiedQuery($area, $staff)->count();
        $items = $this->modifiedQuery($area, $staff)
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->select([
                'c.id', 'c.content', 'c.content_hash', 'c.previous_content', 'c.modified_at',
                'c.modified_ai', 'c.modified_ai_at', 'c.status', 'c.is_dev',
                'su.id as social_user_id', 'su.violation_count', 'cp.page_name',
                'ml.ai_reason', 'ml.ai_categories', 'c.platform_post_id',
            ])
            ->orderBy('c.modified_at')
            ->limit(50)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                return $arr;
            })
            ->toArray();

        $items = $this->postExcerpt->attach($items);

        return $this->json($response, ['total' => $total, 'items' => $items]);
    }

    // ── Segnalazioni: riservate a supervisor e admin ────────────────
    private const REPORT_DENIED = 'Le segnalazioni sono riservate a supervisor e admin.';

    private function isStaff(?object $auth): bool
    {
        return in_array($auth->role ?? '', ['admin', 'supervisor'], true);
    }

    /**
     * Segnalazione per stato, o commento nascosto/in ricorso che resta protetto come tale.
     *
     * @param \stdClass|null $comment
     */
    private function isReport(?object $comment): bool
    {
        if ($comment === null) return false;
        return in_array($comment->status, RetentionService::REPORTABLE_STATUSES, true)
            || (($comment->reportable_at ?? null) !== null && in_array($comment->status, ['hidden', 'appeal_pending'], true));
    }

    /**
     * Toglie il link di ricorso dagli avvisi mostrati ai moderatori: con quello si potrebbe
     * presentare un ricorso a nome dell'autore e poi accettarlo.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hideAppealLinks(ServerRequestInterface $request, array $rows): array
    {
        if ($this->isStaff($request->getAttribute('auth_user'))) return $rows;
        foreach ($rows as &$row) {
            if (!empty($row['removal_reply_text'])) {
                $row['removal_reply_text'] = preg_replace('~\S*appeal\S*token=\S+~i', '[link di ricorso]', (string) $row['removal_reply_text']);
            }
        }
        return $rows;
    }

    /** Toglie le segnalazioni da una query su `comments` (stessa regola di isReport). */
    private function withoutReports(\Illuminate\Database\Query\Builder $query, string $alias = 'comments'): \Illuminate\Database\Query\Builder
    {
        $query->whereNotIn("{$alias}.status", RetentionService::REPORTABLE_STATUSES);
        if (DB::schema()->hasColumn('comments', 'reportable_at')) {
            $query->where(fn($q) => $q->whereNull("{$alias}.reportable_at")
                ->orWhereNotIn("{$alias}.status", ['hidden', 'appeal_pending']));
        }
        return $query;
    }

    /** Ricorsi aperti visibili al ruolo: quelli sulle segnalazioni solo a supervisor e admin. */
    private function pendingAppeals(bool $staff): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('appeal_records as ar')->where('ar.status', 'pending');
        if ($staff) return $query;
        if (DB::schema()->hasColumn('comments', 'reportable_at')) {
            $query->whereNotExists(fn($q) => $q->selectRaw('1')->from('comments as rc')
                ->whereColumn('rc.id', 'ar.comment_id')->whereNotNull('rc.reportable_at'));
        }
        if (DB::schema()->hasColumn('appeal_records', 'previous_status')) {
            $query->where(fn($q) => $q->whereNull('ar.previous_status')
                ->orWhereNotIn('ar.previous_status', RetentionService::REPORTABLE_STATUSES));
        }
        return $query;
    }

    /**
     * Le segnalazioni stanno nella schermata Segnalazioni; senza la licenza di quella schermata
     * tutto resta in coda di revisione. Ricorsi aperti e segnalazioni ancora da decidere si
     * vedono nelle rispettive liste.
     */
    private function modifiedQuery(string $area, bool $staff): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('comments as c')
            ->whereNotNull('c.modified_at')
            ->whereIn('c.status', ['hidden', 'hidden_reportable']);
        if ($area === 'reportable') {
            return $query->where(fn($q) => $q->where('c.status', 'hidden_reportable')->orWhereNotNull('c.reportable_at'));
        }
        if (!$staff || $this->license->hasFeature('reportable_queue')) {
            $query->where('c.status', 'hidden')->whereNull('c.reportable_at');
        }
        return $query;
    }

    // ── POST /api/comments/{id}/modified  ───────────────────────────
    /**
     * Accetta il testo modificato (solo supervisor e admin) o lascia il commento nascosto.
     *
     * @param array<string,string> $args
     */
    public function decideModified(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $body     = (array) $request->getParsedBody();
        $auth     = $request->getAttribute('auth_user');
        $decision = $body['decision'] ?? '';
        if (!in_array($decision, ['accept', 'keep'], true)) {
            return $this->json($response, ['error' => 'Invalid decision. Use accept or keep.'], 422);
        }
        if ($decision === 'accept' && !in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Solo supervisor e admin possono rendere di nuovo visibile un commento.'], 403);
        }

        $commentId = (int) $args['id'];
        if (!$this->isStaff($auth) && $this->isReport(DB::table('comments')->find($commentId))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        $userId    = (int) DB::table('comments')->where('id', $commentId)->value('social_user_id');
        try {
            $result = $this->moderation->decideModified(
                $commentId, $decision, (string) ($body['content_hash'] ?? ''), (int) $auth->sub, trim((string) ($body['note'] ?? '')),
            );
        } catch (\DomainException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 502);
        }

        AuditService::log($auth, 'comment.modified_' . $decision, [
            'comment_id'     => $commentId,
            'social_user_id' => $userId ?: null,
            'note'           => (string) ($body['note'] ?? ''),
        ]);

        return $this->json($response, $result);
    }

    // ── GET /api/queue/reportable  ──────────────────────────────────
    /** Dangerous/potentially illegal comments hidden by AI, awaiting human decision on reporting. */
    public function reportableQueue(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->allowTagNames($request);
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        // Pro gate: il dashboard di revisione contenuti illegali è una feature Pro.
        // L'AI continua comunque a nascondere automaticamente i contenuti pericolosi
        // anche su Free — qui blocchiamo solo l'UI di revisione/escalation.
        if (!$this->license->hasFeature('reportable_queue')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'reportable_queue'], 403);
        }

        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 25), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        $total = DB::table('comments')->where('status', 'escalated_reportable')->count();

        $items = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->where('c.status', 'escalated_reportable')
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.platform_comment_id', 'c.status', 'c.is_dev',
                'su.id as social_user_id', 'su.violation_count', 'su.ban_status',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.stage as ai_stage', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_public_reason', 'ml.ai_categories', 'ml.ai_severity',
                'c.platform_post_id', 'c.modified_at', 'c.previous_content', 'c.modified_ai', 'c.content_hash',
            ])
            ->orderByDesc('c.received_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                $arr['is_reportable'] = true;
                return $arr;
            })
            ->toArray();

        // Solo staff e licenza Pro arrivano fin qui (controlli all'inizio del metodo)
        $items = $this->postExcerpt->attach($items, fill: true);

        return $this->json($response, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'items'    => $items,
        ]);
    }

    // ── GET /api/queue/reportable/archive  ───────────────────────────
    /** Historical reports already escalated to the legal team (reported_legal). */
    public function reportableArchive(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->allowTagNames($request);
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        if (!$this->license->hasFeature('reportable_queue')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'reportable_queue'], 403);
        }

        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 50), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        $total = DB::table('comments')->where('status', 'reported_legal')->count();

        $items = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            ->where('c.status', 'reported_legal')
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.processed_at', 'c.platform_comment_id', 'c.is_dev',
                'c.modified_at', 'c.previous_content',
                'su.display_name', 'su.violation_count',
                'cp.page_name',
                'ml.ai_categories', 'ml.ai_severity', 'ml.human_note', 'ml.human_decided_at',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS reported_by"),
            ])
            ->orderByDesc('c.processed_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                return $arr;
            })
            ->toArray();

        $items = $this->maskUserNames($request, $this->stripModeratorNames($request, $items));
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── POST /api/comments/{id}/report-legal  ────────────────────────
    /**
     * Start the legal-reporting procedure for an illegal comment.
     * The comment stays hidden (never deleted); status becomes reported_legal
     * and it moves to the reports archive. A PDF dossier is downloadable from
     * GET /api/comments/{id}/legal-dossier. The user can still appeal (GDPR).
     *
     * @param array<string,string> $args
     */
    public function reportLegal(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin or supervisor required'], 403);
        }

        if (!$this->license->hasFeature('reportable_queue')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'reportable_queue'], 403);
        }

        $commentId = (int) $args['id'];
        $comment   = DB::table('comments')->find($commentId);
        if (!$comment) {
            return $this->json($response, ['error' => 'Not found'], 404);
        }

        $note = (string) (((array) $request->getParsedBody())['note'] ?? '');
        $now  = date('Y-m-d H:i:s');

        RetentionService::holdReport($commentId);
        DB::table('comments')->where('id', $commentId)->update([
            'status'       => 'reported_legal',
            'processed_at' => $now,
        ]);

        $policyId = DB::table('policies')->where('is_active', 1)->value('id') ?? 1;
        DB::table('moderation_log')->insert([
            'comment_id'       => $commentId,
            'stage'            => 'human',
            'policy_id'        => $policyId,
            'human_user_id'    => $auth->sub,
            'human_decision'   => 'report_legal',
            'human_note'       => $note ?: 'Iter di segnalazione alle autorità avviato',
            'human_decided_at' => $now,
            'final_action'     => 'reported_legal',
            'created_at'       => $now,
        ]);

        AuditService::log($auth, 'comment.report_legal', [
            'comment_id'     => $commentId,
            'social_user_id' => $comment->social_user_id ?? null,
            'note'           => $note,
        ]);

        return $this->json($response, [
            'ok'          => true,
            'comment_id'  => $commentId,
            'dossier_url' => '/api/comments/' . $commentId . '/legal-dossier',
        ]);
    }

    /**
     * Il nome di chi ha deciso è visibile solo a supervisori e admin: ai moderatori si
     * restituisce null (l'interfaccia mostra "un moderatore"). I flag derivati restano.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function stripModeratorNames(ServerRequestInterface $request, array $rows): array
    {
        $role = $request->getAttribute('auth_user')->role ?? '';
        if (in_array($role, ['admin', 'supervisor'], true)) {
            return $rows;
        }
        foreach ($rows as &$row) {
            foreach (['decided_by_name', 'reported_by'] as $k) {
                if (array_key_exists($k, $row)) {
                    $row[$k] = null;
                }
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Pseudonimizzazione dei nomi degli utenti social: solo gli admin vedono il nome reale.
     * A moderatori e supervisori si restituisce "Utente #ID" (come nella coda di revisione).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function maskUserNames(ServerRequestInterface $request, array $rows): array
    {
        if (($request->getAttribute('auth_user')->role ?? '') === 'admin') {
            return $rows;
        }
        foreach ($rows as &$row) {
            $row = $this->maskUserRow($row);
        }
        unset($row);
        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function maskUserRow(array $row): array
    {
        $uid = $row['social_user_id'] ?? ($row['id'] ?? null);
        foreach (['display_name', 'commenter_name'] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = $uid !== null ? 'Utente #' . (int) $uid : 'Utente';
            }
        }
        return $row;
    }

    // ── GET /api/reevaluate/status  (tutti i ruoli: mostra/nasconde il comando) ──
    public function reevaluateStatus(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $isAdmin = (($request->getAttribute('auth_user')->role ?? '') === 'admin');
        return $this->json($response, [
            'available' => $isAdmin && $this->moderation->reevaluateAvailable(),
            'context'   => $this->postContextEnabled(),   // contesto della discussione nel dettaglio
        ]);
    }

    /** Contesto del post attivo: licenza Pro `post_context` + interruttore nelle Impostazioni. */
    private function postContextEnabled(): bool
    {
        if (!$this->license->hasFeature('post_context')) {
            return false;
        }
        try {
            return (string) (DB::table('app_settings')->where('key', 'post_context_enabled')->value('value') ?? '1') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    // ── GET /api/comments/{id}/context  ─────────────────────────────
    /**
     * Contesto della discussione di un commento: riassunto del post, commento padre, commenti
     * precedenti e successivi sullo stesso post, risposte. Gli autori sono solo pseudonimi interni
     * ("Utente #ID"), come nella coda: mai nomi, profili o id Facebook.
     *
     * @param array<string,string> $args
     */
    public function commentContext(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        if (!$this->postContextEnabled()) {
            return $this->json($response, ['error' => 'Contesto del post non attivo.', 'code' => 'license_required'], 403);
        }
        $id = (int) ($args['id'] ?? 0);
        $c  = DB::table('comments')->find($id);
        if (!$c) {
            return $this->json($response, ['error' => 'Commento non trovato.'], 404);
        }
        $staff = $this->isStaff($request->getAttribute('auth_user'));
        if (!$staff && $this->isReport($c)) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        $postId   = (string) $c->platform_post_id;
        $comments = function () use ($staff): \Illuminate\Database\Query\Builder {
            $query = DB::table('comments');
            return $staff ? $query : $this->withoutReports($query);
        };

        $parentId = $c->parent_platform_id ?? null;
        if ($parentId === null || $parentId === '') {
            $parentId = $this->lookupParentId($c);   // commenti precedenti alla migrazione 013
        }

        $summary = null;
        try {
            $summary = DB::table('post_contexts')->where('platform_post_id', $postId)->where('status', 'ready')->value('summary');
        } catch (\Throwable) {}

        $cols = ['id', 'platform_comment_id', 'social_user_id', 'content', 'status', 'received_at', 'is_dev'];
        $parent = null;
        if ($parentId && $parentId !== $postId) {
            $p = $comments()->where('platform_comment_id', $parentId)->first($cols);
            $parent = $p ? $this->contextItem($p, $c) : ['text' => null, 'unavailable' => true];
        }
        $before = $comments()->where('platform_post_id', $postId)->where('id', '<', $id)
            ->orderByDesc('id')->limit(3)->get($cols)->reverse()->values()
            ->map(fn($r) => $this->contextItem($r, $c))->all();
        $after = $comments()->where('platform_post_id', $postId)->where('id', '>', $id)
            ->orderBy('id')->limit(3)->get($cols)
            ->map(fn($r) => $this->contextItem($r, $c))->all();
        $replies = $comments()->where('parent_platform_id', (string) $c->platform_comment_id)
            ->orderBy('id')->limit(3)->get($cols)
            ->map(fn($r) => $this->contextItem($r, $c))->all();

        // Il padre e le risposte non si ripetono nell'elenco cronologico
        $skip   = array_filter([$parent['id'] ?? null]);
        $before = array_values(array_filter($before, fn($x) => !in_array($x['id'], $skip, true)));
        $replyIds = array_column($replies, 'id');
        $after  = array_values(array_filter($after, fn($x) => !in_array($x['id'], $replyIds, true)));

        return $this->json($response, [
            'summary'       => $summary,
            'parent'        => $parent,
            'before'        => $before,
            'replies'       => $replies,
            'after'         => $after,
            'is_reply'      => $parent !== null,
            'total_on_post' => (int) DB::table('comments')->where('platform_post_id', $postId)->count(),
        ]);
    }

    /**
     * Commento padre per i commenti salvati prima della migrazione 013: lo chiede a Facebook e lo memorizza.
     *
     * @param \stdClass $c
     */
    private function lookupParentId(object $c): ?string
    {
        try {
            $page = DB::table('connected_pages')->find($c->page_id);
            if (!$page || empty($page->page_access_token)) return null;
            $fresh = $this->meta->getComment((string) $c->platform_comment_id, $page->page_access_token);
            $pid = $fresh['parent']['id'] ?? null;
            if ($pid && DB::schema()->hasColumn('comments', 'parent_platform_id')) {
                DB::table('comments')->where('id', $c->id)->update(['parent_platform_id' => (string) $pid]);
            }
            return $pid ? (string) $pid : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Un commento del contesto, senza dati personali: pseudonimo, stato semplificato, testo accorciato.
     *
     * @param \stdClass $r
     * @param \stdClass $current
     * @return array<string,mixed>
     */
    private function contextItem(object $r, object $current): array
    {
        $text = trim((string) $r->content);
        if (mb_strlen($text) > 280) {
            $text = rtrim(mb_substr($text, 0, 280)) . '…';
        }
        $state = match ((string) $r->status) {
            'approved'                                          => 'visible',
            'hidden', 'hidden_reportable', 'removed', 'reported_legal' => 'hidden',
            default                                             => 'pending',
        };
        return [
            'id'          => (int) $r->id,
            'who'         => 'Utente #' . (int) $r->social_user_id,
            'same_author' => (int) $r->social_user_id === (int) $current->social_user_id,
            'state'       => $state,
            'text'        => $text !== '' ? $text : null,   // vuoto = anonimizzato dalla retention
            'received_at' => $r->received_at,
        ];
    }

    // ── POST /api/comments/{id}/reevaluate  (admin, Pro edit_recheck) ──
    /**
     * Rimette il commento in pipeline per una seconda valutazione AI.
     *
     * @param array<string,string> $args
     */
    public function reevaluate(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }
        $commentId = (int) ($args['id'] ?? 0);
        try {
            $res = $this->moderation->reevaluateComment($commentId);
        } catch (\InvalidArgumentException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 404);
        } catch (\DomainException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => 'Rivalutazione non riuscita: ' . $e->getMessage()], 502);
        }
        AuditService::log($auth, 'comment.reevaluate', ['comment_id' => $commentId, 'details' => ['esito' => $res['action']]]);
        return $this->json($response, ['ok' => true] + $res);
    }

    // ── GET /api/comments/{id}/legal-dossier  ────────────────────────
    /**
     * Generate (on demand, always re-downloadable) the PDF dossier for the legal team.
     *
     * @param array<string,string> $args
     */
    public function legalDossier(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin or supervisor required'], 403);
        }

        if (!$this->license->hasFeature('reportable_queue')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'reportable_queue'], 403);
        }

        $commentId = (int) $args['id'];
        $row = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND stage IN ('haiku','sonnet'))");
            })
            ->where('c.id', $commentId)
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.processed_at', 'c.is_dev',
                'c.platform_comment_id', 'c.platform_post_id',
                'su.display_name', 'su.platform_user_id', 'su.violation_count', 'su.ban_status',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.stage', 'ml.ai_model', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_public_reason', 'ml.ai_categories', 'ml.ai_severity',
                ...(DB::schema()->hasColumn('comments', 'reportable_content') ? ['c.reportable_content'] : []),
            ])
            ->first();

        if (!$row) {
            return $this->json($response, ['error' => 'Not found'], 404);
        }

        // Who started the legal procedure, and when
        $report = DB::table('moderation_log as ml')
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            ->where('ml.comment_id', $commentId)
            ->where('ml.final_action', 'reported_legal')
            ->orderByDesc('ml.id')
            ->select(['ml.human_decided_at', 'ml.human_note', DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS reported_by")])
            ->first();

        $html = $this->buildLegalDossierHtml((array) $row, $report ? (array) $report : []);

        try {
            // dompdf deve poter SCRIVERE la cache dei font: di default punta dentro
            // vendor/, spesso non scrivibile dall'utente del web server (errore in
            // render()). La spostiamo in una dir temporanea scrivibile a runtime.
            $cacheDir = sys_get_temp_dir() . '/smh-dompdf';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }

            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('tempDir', $cacheDir);
            $options->set('fontDir', $cacheDir);
            $options->set('fontCache', $cacheDir);

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            $response->getBody()->write($dompdf->output());
            return $response
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', 'attachment; filename="dossier-segnalazione-' . $commentId . '.pdf"');
        } catch (\Throwable $e) {
            error_log('[legalDossier] PDF generation failed for comment ' . $commentId . ': ' . $e->getMessage());
            return $this->json($response, [
                'error' => 'Generazione PDF fallita: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Build the HTML for the legal dossier PDF.
     *
     * @param array<string,mixed> $c
     * @param array<string,mixed> $report
     */
    private function buildLegalDossierHtml(array $c, array $report): string
    {
        $e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $cats = is_array($c['ai_categories'] ?? null)
            ? $c['ai_categories']
            : (json_decode($c['ai_categories'] ?? '[]', true) ?: []);
        $catsStr   = $e(implode(', ', $cats));
        $generated = date('d/m/Y H:i');

        $row = fn($label, $val) =>
            '<tr><td style="font-weight:bold;width:38%;background:#f4f4f4;padding:6px 8px;border:1px solid #ccc">'
            . $e($label) . '</td><td style="padding:6px 8px;border:1px solid #ccc">' . $val . '</td></tr>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#222}'
            . 'h1{font-size:16px;margin:0 0 2px}h2{font-size:12px;margin:16px 0 6px;color:#444}'
            . 'table{border-collapse:collapse;width:100%}.muted{color:#777;font-size:9px}'
            . '.box{border:1px solid #ccc;background:#fafafa;padding:8px;white-space:pre-wrap}'
            . '</style></head><body>'
            . '<h1>Dossier di segnalazione — contenuto illecito</h1>'
            . '<div class="muted">Documento generato automaticamente il ' . $generated
            . ' · Riferimento commento #' . $e($c['id']) . '</div>'
            . '<h2>Procedura</h2><table>'
            . $row('Avviata da', $e($report['reported_by'] ?? '—'))
            . $row('Data avvio iter', $e($report['human_decided_at'] ?? $c['processed_at'] ?? '—'))
            . $row('Note moderatore', $e($report['human_note'] ?? '—'))
            . '</table>'
            . '<h2>Pagina</h2><table>'
            . $row('Nome pagina', $e($c['page_name']))
            . $row('ID pagina Facebook', $e($c['facebook_page_id']))
            . $row('ID post', $e($c['platform_post_id']))
            . '</table>'
            . '<h2>Autore del commento</h2><table>'
            . $row('Nome visualizzato', $e($c['display_name']))
            . $row('Identificativo pseudonimizzato', $e($c['platform_user_id']))
            . $row('Violazioni totali', $e($c['violation_count']))
            . $row('Stato ban', $e($c['ban_status']))
            . '</table>'
            . '<h2>Commento</h2>'
            . '<table>' . $row('ID commento Facebook', $e($c['platform_comment_id'])) . '</table>'
            . '<div class="box">' . $e($c['reportable_content'] ?? $c['content']) . '</div>'
            . (isset($c['reportable_content']) && $c['reportable_content'] !== $c['content']
                ? '<h2>Testo dopo una modifica dell\'autore</h2><div class="box">' . $e($c['content']) . '</div>' : '')
            . '<table style="margin-top:6px">'
            . $row('Ricevuto il', $e($c['received_at']))
            . $row('Nascosto/segnalato il', $e($c['processed_at']))
            . '</table>'
            . '<h2>Analisi AI</h2><table>'
            . $row('Modello / stadio', $e(($c['ai_model'] ?? '—') . ' (' . ($c['stage'] ?? '—') . ')'))
            . $row('Decisione', $e($c['ai_decision']))
            . $row('Confidenza', $e($c['ai_confidence']))
            . $row('Severità', $e($c['ai_severity']))
            . $row('Categorie', $catsStr)
            . $row('Motivazione interna', $e($c['ai_reason']))
            . $row('Motivazione pubblica', $e($c['ai_public_reason']))
            . '</table>'
            . '<p class="muted" style="margin-top:18px">Il commento è stato nascosto al pubblico e non eliminato. '
            . 'I dati identificativi diretti sono pseudonimizzati secondo la policy GDPR dell\'installazione.</p>'
            . '</body></html>';
    }

    // ── GET /api/appeals  ───────────────────────────────────────────
    /** Returns pending appeal requests, newest first. */
    public function appealQueue(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 25), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        $staff = $this->isStaff($request->getAttribute('auth_user'));
        $total = $this->pendingAppeals($staff)->count();

        $items = $this->pendingAppeals($staff)
            ->join('comments as c', 'c.id', '=', 'ar.comment_id')
            ->join('social_users as su', 'su.id', '=', 'ar.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->select([
                'ar.id as appeal_id', 'ar.appeal_text', 'ar.submitted_at',
                'c.id as comment_id', 'c.content', 'c.status as comment_status',
                'c.platform_comment_id', 'c.platform_post_id',
                'c.modified_at', 'c.previous_content', 'c.modified_ai', 'c.content_hash',
                'su.id as social_user_id', 'su.display_name', 'su.violation_count',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.ai_reason', 'ml.ai_public_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.removal_reply_text',
            ])
            ->orderBy('ar.submitted_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                return $arr;
            })
            ->toArray();
        $items = $this->hideAppealLinks($request, $items);
        $items = $this->postExcerpt->attach($items);

        $items = $this->maskUserNames($request, $items);
        return $this->json($response, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'items'    => $items,
        ]);
    }

    // ── POST /api/appeals/{id}/decide  ──────────────────────────────
    /**
     * Accept or reject an appeal. Accepting unhides the comment on Facebook.
     *
     * @param array<string,string> $args
     */
    public function decideAppeal(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $body     = (array) $request->getParsedBody();
        $auth     = $request->getAttribute('auth_user');
        $decision = $body['decision'] ?? ''; // accept | reject

        if (!in_array($decision, ['accept', 'reject'], true)) {
            return $this->json($response, ['error' => 'Invalid decision. Use accept or reject.'], 422);
        }

        $appeal = DB::table('appeal_records')->find((int) $args['id']);
        if (!$appeal) {
            return $this->json($response, ['error' => 'Appeal not found.'], 404);
        }
        if ($appeal->status !== 'pending') {
            return $this->json($response, ['error' => 'Appeal already reviewed.'], 409);
        }

        $edited = DB::table('comments')->find((int) $appeal->comment_id);
        // Un ricorso vale solo per il nascondimento che contesta.
        if ($edited !== null && $edited->status !== 'appeal_pending') {
            DB::table('appeal_records')->where('id', $appeal->id)->update(['status' => 'rejected', 'reviewed_at' => date('Y-m-d H:i:s'), 'reviewer_note' => 'Ricorso superato da un\'altra decisione']);
            return $this->json($response, ['error' => 'Ricorso superato: il commento è già stato deciso in altro modo. L\'ho chiuso.'], 409);
        }
        if (!$this->isStaff($auth) && ($this->isReport($edited)
            || in_array($appeal->previous_status ?? '', RetentionService::REPORTABLE_STATUSES, true))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        if ($edited !== null && ($edited->modified_at ?? null) !== null
            && !hash_equals((string) $edited->content_hash, (string) ($body['content_hash'] ?? ''))) {
            return $this->json($response, ['error' => 'L\'autore ha modificato il commento: aggiorna e rileggi prima di decidere.'], 409);
        }

        // Training AI (Pro): un ricorso è sempre una revisione del verdetto dell'AI → serve una nota
        // di addestramento (campo separato dalla motivazione, che va all'utente).
        $trainingNote = null;
        try {
            $need = $this->training->requirementFor((int) $appeal->comment_id, $decision === 'accept' ? 'unhide' : 'hide', (string) ($auth->role ?? ''), true);
        } catch (\Throwable) {
            $need = null;   // tabelle non ancora migrate
        }
        if ($need !== null) {
            $trainingNote = trim((string) ($body['training_note'] ?? ''));
            if (mb_strlen($trainingNote) < AiTrainingService::MIN_NOTE_CHARS) {
                return $this->json($response, [
                    'error'     => 'Serve una nota di addestramento (almeno ' . AiTrainingService::MIN_NOTE_CHARS . ' caratteri): spiega perché rinforzi o correggi la decisione dell\'AI.',
                    'code'      => 'training_note_required',
                    'kind'      => $need['kind'],
                    'min_chars' => AiTrainingService::MIN_NOTE_CHARS,
                ], 422);
            }
        }

        DB::table('appeal_records')->where('id', $appeal->id)->update([
            'status'        => $decision === 'accept' ? 'accepted' : 'rejected',
            'reviewed_by'   => $auth->sub,
            'reviewed_at'   => date('Y-m-d H:i:s'),
            'reviewer_note' => $body['note'] ?? '',
        ]);

        AuditService::log($auth, 'appeal.' . $decision, [
            'comment_id'     => (int) $appeal->comment_id,
            'social_user_id' => $appeal->social_user_id ?? null,
            'note'           => (string) ($body['note'] ?? ''),
        ]);

        if ($decision === 'accept') {
            $result = $this->moderation->applyHumanDecision(
                commentId:   (int) $appeal->comment_id,
                decision:    'unhide',
                adminUserId: $auth->sub,
                note:        $body['note'] ?? 'Appeal accepted',
            );
            // applyHumanDecision sets status = 'approved' — already correct
            return $this->json($response, array_merge($result, ['appeal_decision' => 'accepted'], $this->recordAppealTraining($auth, (int) $appeal->comment_id, $trainingNote, 'visible')));
        }

        // Reject: comment stays hidden — restore status from appeal_pending → hidden
        $comment = DB::table('comments')->find((int) $appeal->comment_id);
        $page    = $comment ? DB::table('connected_pages')->find($comment->page_id) : null;

        // Una segnalazione contestata torna segnalazione, non un semplice commento nascosto.
        $previous = (string) ($appeal->previous_status ?? '');
        DB::table('comments')->where('id', $appeal->comment_id)->update([
            'status'       => in_array($previous, RetentionService::REPORTABLE_STATUSES, true) ? $previous : 'hidden',
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
        // Chi ha rigettato il ricorso ha visto anche l'eventuale testo modificato.
        ModerationService::clearModified((int) $appeal->comment_id, forgetOriginal: false, onlyHash: (string) ($body['content_hash'] ?? ''));

        if ($comment && $page && $comment->platform_comment_id) {
            $reviewerNote = trim($body['note'] ?? '');
            $replyText    = "Il tuo ricorso è stato esaminato dai nostri moderatori. La decisione di nascondere il commento è stata confermata.";
            if ($reviewerNote) {
                $replyText .= "\n\nMotivazione: {$reviewerNote}";
            }
            $this->meta->replyToComment(
                $comment->platform_comment_id,
                $replyText,
                $page->page_access_token,
            );
        }

        DB::table('moderation_log')->insertGetId([
            'comment_id'        => $appeal->comment_id,
            'stage'             => 'human',
            'policy_id'         => DB::table('policies')->where('is_active', 1)->value('id') ?? 1,
            'human_user_id'     => $auth->sub,
            'human_decision'    => 'hide',
            'human_note'        => 'Appeal rejected: ' . ($body['note'] ?? ''),
            'human_decided_at'  => date('Y-m-d H:i:s'),
            'removal_reply_sent'=> isset($replyText) ? 1 : 0,
            'removal_reply_text'=> $replyText ?? null,
            'final_action'      => 'hidden',
            'created_at'        => date('Y-m-d H:i:s'),
        ]);

        return $this->json($response, ['action' => 'appeal_rejected', 'comment_id' => $appeal->comment_id]
            + $this->recordAppealTraining($auth, (int) $appeal->comment_id, $trainingNote, 'hidden'));
    }

    /**
     * Registra la nota di addestramento di un ricorso già deciso. Mai bloccante: la decisione è
     * applicata, una nota non registrata non deve far fallire la risposta.
     *
     * @param 'hidden'|'visible' $outcome
     * @return array{training?:array{count:int,target:int,completed:bool}}
     */
    private function recordAppealTraining(?object $auth, int $commentId, ?string $note, string $outcome): array
    {
        if ($note === null) return [];
        try {
            $rec = $this->training->record($commentId, isset($auth->sub) ? (int) $auth->sub : null, $note, $outcome, false);
            AuditService::log($auth, 'ai_training.note', [
                'comment_id' => $commentId, 'note' => $note, 'details' => ['kind' => $rec['kind'], 'posthumous' => false, 'appeal' => true],
            ]);
            return ['training' => ['count' => $rec['count'], 'target' => $rec['target'], 'completed' => $rec['completed']]];
        } catch (\Throwable) {
            return [];
        }
    }

    // ── GET /api/mentions  ──────────────────────────────────────────
    /**
     * Menzioni delle pagine collegate sotto post di altre pagine (Enterprise). Sola lettura:
     * non sono moderabili con il token della pagina. Autori pseudonimizzati come nelle altre liste.
     */
    public function mentions(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        if (!$this->license->canViewMentions()) {
            return $this->json($response, ['error' => 'Enterprise license required', 'feature' => 'mentions'], 403);
        }

        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 50), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        try {
            $query = DB::table('mentions as m')
                ->join('connected_pages as cp', 'cp.id', '=', 'm.page_id')
                ->leftJoin('social_users as su', 'su.id', '=', 'm.social_user_id');
            $total = (clone $query)->count();
            $items = $query
                ->select([
                    'm.id', 'm.excerpt', 'm.mentioned_at', 'm.received_at',
                    'm.platform_comment_id', 'm.platform_post_id',
                    'cp.page_name', 'cp.page_id as facebook_page_id',
                    'm.social_user_id', 'su.display_name',
                ])
                ->orderByDesc('m.mentioned_at')
                ->offset(($page - 1) * $limit)
                ->limit($limit)
                ->get()
                ->map(function ($row) {
                    $arr = (array) $row;
                    // Senza autore noto niente display_name: maskUserRow() ripiegherebbe sull'id della menzione.
                    if ($arr['social_user_id'] === null) unset($arr['display_name']);
                    return $arr;
                })
                ->toArray();
        } catch (\Throwable) {
            $total = 0;   // tabella non ancora migrata
            $items = [];
        }

        $items = $this->maskUserNames($request, $items);
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── GET /api/comments/hidden  ────────────────────────────────────
    /** All hidden comments (pending appeal or confirmed). */
    public function hiddenComments(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->allowTagNames($request);
        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 25), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));
        $signal   = $params['signal']   ?? 'all';
        $category = $params['category'] ?? '';

        $query = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->leftJoin('appeal_records as ar', function ($join) {
                $join->on('ar.comment_id', '=', 'c.id')
                     ->whereRaw('ar.id = (SELECT MAX(id) FROM appeal_records WHERE comment_id = c.id)');
            })
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            // Un commento è "nascosto" dal punto di vista del pubblico in tutti
            // questi stati. Mostriamoli insieme: l'operatore vede dove sono nel
            // workflow tramite badge (sotto, in is_reportable + pending_legal_review).
            // - 'hidden' / 'hidden_reportable': flusso completato
            // - 'escalated_reportable':         in attesa di valutazione legale (auto-hide AI)
            ->whereIn('c.status', ['hidden', 'hidden_reportable', 'escalated_reportable']);
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            $this->withoutReports($query, 'c');
        }

        if ($signal === 'fact_check') {
            $query->where('ml.ai_fact_check_suggested', 1);
        } elseif ($signal === 'whataboutism') {
            $query->where('ml.ai_whataboutism_suggested', 1);
        } elseif ($signal === 'any') {
            $query->where(function ($q) {
                $q->where('ml.ai_fact_check_suggested', 1)
                  ->orWhere('ml.ai_whataboutism_suggested', 1);
            });
        } elseif ($signal === 'none') {
            $query->where('ml.ai_fact_check_suggested', 0)
                  ->where('ml.ai_whataboutism_suggested', 0);
        }

        if ($category !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $category) === 1) {
            $query->whereRaw('JSON_CONTAINS(ml.ai_categories, ?)', [json_encode($category)]);
        }

        $total = (clone $query)->count();

        $items = $query
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.processed_at', 'c.status', 'c.is_dev',
                'c.platform_comment_id', 'c.platform_post_id', 'c.modified_at', 'c.previous_content',
                'su.id as social_user_id', 'su.display_name', 'su.violation_count',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_public_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.removal_reply_text', 'ml.human_decision',
                'ml.ai_fact_check_suggested', 'ml.ai_fact_check_confidence',
                'ml.ai_whataboutism_suggested', 'ml.ai_whataboutism_confidence',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS decided_by_name"),
                'ar.id as appeal_id', 'ar.status as appeal_status', 'ar.submitted_at as appeal_submitted_at',
            ])
            ->orderByDesc('c.processed_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories']  = json_decode($arr['ai_categories'] ?? '[]', true);
                // is_reportable = comment è stato (o è ancora) categorizzato come reportable.
                // Vero sia per 'hidden_reportable' (umano ha confermato) che per
                // 'escalated_reportable' (auto-hide AI in attesa di revisione legale).
                $arr['is_reportable']  = in_array($arr['status'], ['hidden_reportable', 'escalated_reportable'], true);
                // Sotto-stato: solo quando ancora in attesa di valutazione umana.
                // La UI usa questo flag per mostrare un badge "⏳ in attesa" diverso
                // dal generico "⚠️ segnalabile".
                $arr['pending_legal_review'] = $arr['status'] === 'escalated_reportable';
                $arr['has_appeal']     = !is_null($arr['appeal_id']);
                // Chi ha nascosto: il nome c'è solo se human_user_id era valorizzato,
                // cioè quando un moderatore ha agito (hide o conferma reportable).
                // L'auto-hide dell'AI lascia human_user_id NULL → nessun nome.
                $arr['hidden_by_human'] = !is_null($arr['decided_by_name']);
                return $arr;
            })
            ->toArray();
        $items = $this->hideAppealLinks($request, $items);

        $items = $this->maskUserNames($request, $this->stripModeratorNames($request, $items));
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── POST /api/comments/{id}/decide  ─────────────────────────────
    /**
     * Apply a human moderation decision (allow / hide / unhide / keep_hidden).
     *
     * @param array<string,string> $args
     */
    public function decide(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $auth = $request->getAttribute('auth_user');

        $decision = $body['decision'] ?? '';
        if (!in_array($decision, ['allow', 'hide', 'unhide', 'keep_hidden', 'restore'], true)) {
            return $this->json($response, ['error' => 'Invalid decision.'], 422);
        }

        $isSupervisor  = $this->isStaff($auth);
        $target        = DB::table('comments')->find((int) $args['id']);
        $commentStatus = (string) ($target->status ?? '');
        if (!$isSupervisor && $this->isReport($target)) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }

        // Contesto per il registro di audit (prima che la decisione cambi qualcosa).
        $requested   = $decision;
        $auditUserId = (int) (DB::table('comments')->where('id', (int) $args['id'])->value('social_user_id') ?? 0);
        $violBefore  = (int) (DB::table('social_users')->where('id', $auditUserId)->value('violation_count') ?? 0);

        // "Approva (senza risposta)" su un commento NASCOSTO: ripristina e scala la violazione
        // (stesso effetto di unhide). Riservato a supervisor e admin; solo commenti 'hidden'
        // (segnalazioni legali e ricorsi hanno i loro flussi).
        if ($decision === 'restore') {
            if (!$isSupervisor) {
                return $this->json($response, ['error' => 'Solo supervisor e admin possono ripristinare un commento nascosto.'], 403);
            }
            if ($commentStatus !== 'hidden') {
                return $this->json($response, ['error' => 'Solo i commenti nascosti possono essere ripristinati da qui (segnalazioni e ricorsi hanno un flusso dedicato).'], 409);
            }
            $decision = 'unhide';
        }

        if ($decision === 'keep_hidden' && !in_array($commentStatus, ['escalated_reportable', 'hidden_reportable'], true)) {
            if (!$isSupervisor) {
                return $this->json($response, ['error' => self::REPORT_DENIED], 403);
            }
            return $this->json($response, ['error' => '"Mantieni nascosto" vale solo per le segnalazioni.'], 409);
        }
        if ($commentStatus === 'appeal_pending') {
            return $this->json($response, ['error' => 'C\'è un ricorso aperto: decidi dalla sezione Ricorsi.'], $isSupervisor ? 409 : 403);
        }

        // Rendere visibile un commento nascosto senza ricorso: solo supervisor e admin.
        // I moderatori ripristinano accettando il ricorso (/appeals).
        if (in_array($decision, ['allow', 'unhide'], true)) {
            if (!$isSupervisor && in_array($commentStatus, ['hidden', 'hidden_reportable', 'reported_legal', 'removed', 'appeal_pending'], true)) {
                return $this->json($response, ['error' => 'Solo supervisor e admin possono ripristinare un commento nascosto senza ricorso.'], 403);
            }
            // Su un commento nascosto "approva" è un ripristino: va reso visibile e scalata la violazione.
            if (in_array($commentStatus, ['hidden', 'hidden_reportable', 'escalated_reportable', 'reported_legal'], true)) {
                $decision = 'unhide';
            }
        }

        // Nascondere un commento GIÀ APPROVATO: solo supervisor e admin, e solo con avviso.
        if ($decision === 'hide' && $commentStatus === 'approved') {
            if (!$isSupervisor) {
                return $this->json($response, ['error' => 'Solo supervisor e admin possono nascondere un commento già approvato.'], 403);
            }
            if (!empty($body['silent'])) {
                return $this->json($response, ['error' => 'Un commento già approvato può essere nascosto solo con avviso.'], 422);
            }
        }

        // Nascondimento silenzioso = override delle impostazioni di notifica:
        // riservato a supervisor e admin (il pulsante è nascosto ai moderatori in UI,
        // qui l'enforcement vero).
        if (!empty($body['silent']) && !in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Solo supervisor e admin possono nascondere senza avviso.'], 403);
        }

        // Training AI (Pro): se la raccolta è attiva e questa decisione rinforza o corregge il
        // verdetto dell'AI serve una nota. Controllo PRIMA di applicare qualsiasi cosa.
        // Vale anche in modalità sviluppo: la raccolta di note non tocca Facebook.
        $trainingNote = null;
        try {
            $need = $this->training->requirementFor((int) $args['id'], $decision, (string) ($auth->role ?? ''));
        } catch (\Throwable) {
            $need = null;   // tabelle non ancora migrate: nessun obbligo
        }
        if ($need !== null) {
            $trainingNote = trim((string) ($body['training_note'] ?? ''));
            if (mb_strlen($trainingNote) < AiTrainingService::MIN_NOTE_CHARS) {
                return $this->json($response, [
                    'error'     => 'Serve una nota di addestramento (almeno ' . AiTrainingService::MIN_NOTE_CHARS . ' caratteri): spiega perché rinforzi o correggi la decisione dell\'AI.',
                    'code'      => 'training_note_required',
                    'kind'      => $need['kind'],
                    'min_chars' => AiTrainingService::MIN_NOTE_CHARS,
                ], 422);
            }
        }

        // Commento modificato mentre era nascosto: si rende visibile solo il testo che è stato letto.
        if (in_array($decision, ['allow', 'unhide'], true)) {
            $row = DB::table('comments')->find((int) $args['id']);
            if ($row !== null && ($row->modified_at ?? null) !== null) {
                if (in_array($commentStatus, ['hidden', 'hidden_reportable'], true)) {
                    return $this->json($response, ['error' => 'Commento modificato: decidi dalla sezione "Nascosti e poi modificati".'], 409);
                }
                if (!hash_equals((string) $row->content_hash, (string) ($body['content_hash'] ?? ''))) {
                    return $this->json($response, ['error' => 'Il testo è cambiato: aggiorna e rileggi.'], 409);
                }
            }
        }

        if ($this->isDevMode()) {
            // Solo valori presenti nell'ENUM comments.status: 'dev_approved' non esiste e
            // faceva fallire la query (Data truncated). Approvare non tocca Facebook,
            // quindi 'approved' è lo stato reale anche in dev mode.
            $status = match($decision) {
                'hide'        => 'hidden',
                'keep_hidden' => 'hidden_reportable',
                default       => 'approved',
            };
            $status === 'approved'
                ? RetentionService::releaseReport((int) $args['id'])
                : RetentionService::holdIfReportable((int) $args['id']);
            if ($status === 'approved') {
                ModerationService::clearModified((int) $args['id'], forgetOriginal: true);
            }
            DB::table('comments')->where('id', (int) $args['id'])->update([
                'status'       => $status,
                'is_dev'       => 1,
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            // Anche in modalità sviluppo la decisione umana resta nel registro: serve alle statistiche
            // del prompt e al training. Si aggiorna l'ultima valutazione, come nel flusso reale.
            $lastLog = DB::table('moderation_log')->where('comment_id', (int) $args['id'])
                ->whereRaw("COALESCE(final_action, '') <> 'comment_edited'")->orderByDesc('id')->first();
            if ($lastLog) {
                DB::table('moderation_log')->where('id', $lastLog->id)->update([
                    'human_user_id'    => $auth->sub ?? null,
                    'human_decision'   => match ($decision) { 'allow' => 'allow', 'hide', 'keep_hidden' => 'hide', default => 'unhide' },
                    'human_note'       => (string) ($body['note'] ?? ''),
                    'human_decided_at' => date('Y-m-d H:i:s'),
                    'final_action'     => $status === 'hidden' || $status === 'hidden_reportable' ? 'hidden' : 'approved',
                ]);
            }
            $this->auditDecision($auth, $requested, (int) $args['id'], $auditUserId, $commentStatus, $violBefore, $body, null, null, true);
            $devResult = [
                'dev_mode' => true,
                'action'   => $status,
                'note'     => 'Dev mode active — no real action taken.',
            ];
            return $this->json($response, $devResult + $this->saveDecisionTraining($auth, (int) $args['id'], $decision, $trainingNote));
        }

        // Testo dell'avviso scritto dal moderatore (solo nascondimento con avviso).
        // Il link di ricorso viene accodato dal server: qui NON va incluso.
        $replyText = null;
        if ($decision === 'hide' && empty($body['silent']) && isset($body['reply_text'])) {
            if (!is_string($body['reply_text'])) {
                return $this->json($response, ['error' => 'reply_text must be a string.'], 422);
            }
            $replyText = trim($body['reply_text']);
            if (mb_strlen($replyText) > 2000) {
                return $this->json($response, ['error' => 'reply_text too long (max 2000 characters).'], 422);
            }
            if ($replyText === '') $replyText = null;
        }

        $result = $this->moderation->applyHumanDecision(
            commentId:   (int) $args['id'],
            decision:    $decision,
            adminUserId: $auth->sub,
            note:        $body['note'] ?? '',
            silent:      (bool) ($body['silent'] ?? false),
            replyText:   $replyText,
        );

        $this->auditDecision($auth, $requested, (int) $args['id'], $auditUserId, $commentStatus, $violBefore, $body, $replyText, $result, false);

        if (!isset($result['error'])) {
            $result += $this->saveDecisionTraining($auth, (int) $args['id'], $decision, $trainingNote);
        }

        return $this->json($response, $result);
    }

    /**
     * Registra la nota di addestramento di una decisione già applicata.
     * Una nota non registrata non deve far fallire la risposta: la decisione c'è comunque.
     *
     * @return array{training?: array{count:int, target:int, completed:bool}}
     */
    private function saveDecisionTraining(?object $auth, int $commentId, string $decision, ?string $note): array
    {
        if ($note === null) {
            return [];
        }
        try {
            $outcome = in_array($decision, ['allow', 'unhide', 'restore'], true) ? 'visible' : 'hidden';
            $rec = $this->training->record($commentId, isset($auth->sub) ? (int) $auth->sub : null, $note, $outcome, false);
            AuditService::log($auth, 'ai_training.note', [
                'comment_id' => $commentId, 'note' => $note, 'details' => ['kind' => $rec['kind'], 'posthumous' => false],
            ]);
            return ['training' => ['count' => $rec['count'], 'target' => $rec['target'], 'completed' => $rec['completed']]];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Registro di audit di una decisione umana su un commento (chi, cosa, prima/dopo).
     *
     * @param array<string,mixed>      $body
     * @param array<string,mixed>|null $result
     */
    private function auditDecision(
        ?object $auth, string $requested, int $commentId, int $userId, string $statusBefore,
        int $violBefore, array $body, ?string $replyText, ?array $result, bool $dev,
    ): void {
        $action = match ($requested) {
            'allow'       => 'comment.approve',
            'hide'        => 'comment.hide',
            'keep_hidden' => 'comment.keep_hidden',
            default       => 'comment.restore',   // restore / unhide (anche da Segnalazioni)
        };
        $details = array_filter([
            'requested'         => $requested,
            'status_before'     => $statusBefore,
            'status_after'      => (string) DB::table('comments')->where('id', $commentId)->value('status'),
            'silent'            => !empty($body['silent']) ? true : null,
            'reply_text'        => $replyText,
            'violations_before' => $violBefore,
            'violations_after'  => (int) (DB::table('social_users')->where('id', $userId)->value('violation_count') ?? 0),
            'ban_action'        => $result['ban_action'] ?? null,
            'fb_hidden'         => ($result !== null && array_key_exists('fb_hidden', $result)) ? $result['fb_hidden'] : null,
            'dev_mode'          => $dev ? true : null,
        ], static fn ($v) => $v !== null);

        AuditService::log($auth, $action, [
            'comment_id'     => $commentId,
            'social_user_id' => $userId ?: null,
            'note'           => (string) ($body['note'] ?? ''),
            'details'        => $details,
        ]);
    }

    // ── GET /api/comments/{id}/hide-reply-preview  ──────────────────
    /**
     * Testo precompilato dell'avviso per il modale "Nascondi e rispondi" (senza link di ricorso).
     *
     * @param array<string,string> $args
     */
    public function hideReplyPreview(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        if (!$this->isStaff($request->getAttribute('auth_user'))
            && $this->isReport(DB::table('comments')->find((int) $args['id']))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }
        $preview = $this->moderation->hideReplyPreview((int) $args['id']);
        return $this->json($response, $preview, isset($preview['error']) ? 404 : 200);
    }

    // ── POST /api/comments/{id}/reply  ──────────────────────────────
    /**
     * Post a public reply on Facebook without removing the comment.
     * Used for fact-check, educational replies, and assisted removal replies.
     *
     * @param array<string,string> $args
     */
    public function reply(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        if ($this->isDevMode()) {
            return $this->json($response, [
                'dev_mode' => true,
                'action'   => 'dev_reply_skipped',
                'note'     => 'Dev mode active — reply not sent.',
            ]);
        }

        if (!$this->isStaff($request->getAttribute('auth_user'))
            && $this->isReport(DB::table('comments')->find((int) $args['id']))) {
            return $this->json($response, ['error' => self::REPORT_DENIED], 403);
        }

        $body = (array) $request->getParsedBody();
        $text = trim((string) ($body['text'] ?? ''));
        if (empty($text)) {
            return $this->json($response, ['error' => 'Reply text is required.'], 422);
        }

        $comment = DB::table('comments')->find((int) $args['id']);
        if (!$comment) return $this->json($response, ['error' => 'Comment not found.'], 404);

        $page = DB::table('connected_pages')->find($comment->page_id);
        if (!$page) return $this->json($response, ['error' => 'Page not found.'], 404);

        $res  = $this->meta->replyToCommentResult(
            $comment->platform_comment_id,
            $text,
            $page->page_access_token,
        );
        $sent = $res['ok'];

        $log = DB::table('moderation_log')
            ->where('comment_id', $comment->id)
            ->orderByDesc('id')->first();

        if ($log) {
            DB::table('moderation_log')->where('id', $log->id)->update([
                'removal_reply_sent' => $sent ? 1 : 0,
                'removal_reply_text' => $text,
            ]);
        }

        AuditService::log($request->getAttribute('auth_user'), 'comment.reply', [
            'comment_id'     => (int) $comment->id,
            'social_user_id' => $comment->social_user_id ?? null,
            'details'        => ['sent' => $sent, 'text' => $text],
        ]);

        if (!$sent) {
            return $this->json($response, [
                'error' => 'Facebook ha rifiutato la risposta: ' . ($res['error'] ?? 'motivo sconosciuto'),
                'sent'  => false,
            ], 502);
        }

        return $this->json($response, ['sent' => true]);
    }

    // ── GET /api/users/{id}  ─────────────────────────────────────────
    /**
     * Social user detail with ban history.
     *
     * @param array<string,string> $args
     */
    public function userDetail(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $user = DB::table('social_users')->find((int) $args['id']);
        if (!$user) {
            return $this->json($response, ['error' => 'Not found'], 404);
        }

        $banHistory = DB::table('ban_records as b')
            ->leftJoin('admin_users as a', 'a.id', '=', 'b.admin_user_id')
            ->where('b.social_user_id', $user->id)
            ->select(['b.*', 'a.name as admin_name'])
            ->orderByDesc('b.created_at')
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();

        $recent = DB::table('comments')->where('social_user_id', $user->id);
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            $this->withoutReports($recent);
        }
        // Colonne esplicite: la riga contiene il token di ricorso e le copie protette dei testi.
        $recentComments = $recent
            ->orderByDesc('received_at')
            ->limit(10)
            ->get(['id', 'page_id', 'social_user_id', 'platform_comment_id', 'platform_post_id', 'content', 'status', 'is_dev', 'received_at', 'processed_at'])
            ->map(fn($r) => (array) $r)
            ->toArray();

        return $this->json($response, [
            'user'            => $this->maskUserNames($request, [(array) $user])[0],
            'ban_status'      => $this->ban->getUserBanStatus($user->id),
            'ban_history'     => $banHistory,
            'recent_comments' => $recentComments,
        ]);
    }

    // ── POST /api/users/{id}/ban  ─────────────────────────────────────
    /**
     * Manually ban a user (admin or moderator).
     *
     * @param array<string,string> $args
     */
    public function banUser(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $auth = $request->getAttribute('auth_user');

        if (!in_array($auth->role ?? '', ['admin', 'moderator'], true)) {
            return $this->json($response, ['error' => 'Moderator or admin required'], 403);
        }

        $result = $this->ban->applyUserBan(
            socialUserId: (int) $args['id'],
            pageId:       ((int) ($body['page_id'] ?? 0)) ?: null,
            logId:        0,
            commentId:    0,
            decidedBy:    'human',
            adminUserId:  $auth->sub,
            reason:       $body['reason'] ?? 'Manual ban by admin',
            categories:   $body['categories'] ?? [],
        );

        AuditService::log($auth, 'user.ban', [
            'social_user_id' => (int) $args['id'],
            'note'           => (string) ($body['reason'] ?? 'Manual ban by admin'),
            'details'        => ['result' => $result],
        ]);

        return $this->json($response, ['action' => $result]);
    }

    // ── DELETE /api/users/{id}/ban  ──────────────────────────────────
    /**
     * Lift a user ban (admin or moderator).
     *
     * @param array<string,string> $args
     */
    public function liftBan(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $auth   = $request->getAttribute('auth_user');
        $body   = (array) $request->getParsedBody();

        if (!in_array($auth->role ?? '', ['admin', 'moderator'], true)) {
            return $this->json($response, ['error' => 'Moderator or admin required'], 403);
        }

        $lifted = $this->ban->liftBan(
            socialUserId: (int) $args['id'],
            adminUserId:  $auth->sub,
            reason:       $body['reason'] ?? '',
        );

        AuditService::log($auth, 'user.unban', [
            'social_user_id' => (int) $args['id'],
            'note'           => (string) ($body['reason'] ?? ''),
            'details'        => ['lifted' => $lifted],
        ]);

        return $this->json($response, ['lifted' => $lifted]);
    }

    // ── GET /api/stats  ─────────────────────────────────────────────
    /**
     * Dashboard summary stats. Split tra:
     *   - basic counters (sempre Free) → queue/reportable/hidden/appeals counts,
     *     active_bans. Servono al navbar e ai badge "in attesa".
     *   - advanced_stats (Pro) → 30-day breakdown, distribuzione per stage,
     *     decisioni AI, sub-call Sonnet, trend. Servono allo schermo Statistiche.
     */
    public function stats(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $since = date('Y-m-d H:i:s', strtotime('-30 days'));

        // Counters Free — sempre disponibili (necessari per il navbar).
        // Nota: hidden_total include anche 'escalated_reportable' perché quei
        // commenti sono effettivamente nascosti su Facebook e ora appaiono nella
        // schermata "Commenti nascosti" insieme agli altri.
        $hiddenStatuses = ['hidden', 'hidden_reportable', 'escalated_reportable'];
        $staff = $this->isStaff($request->getAttribute('auth_user'));
        $data = [
            'queue_pending'      => DB::table('comments')->where('status', 'escalated_human')->count(),
            'queue_reportable'   => $staff ? DB::table('comments')->where('status', 'escalated_reportable')->count() : 0,
            'hidden_total'       => ($staff ? DB::table('comments') : $this->withoutReports(DB::table('comments')))
                ->whereIn('status', $hiddenStatuses)->count(),
            'appeals_pending'    => $this->pendingAppeals($staff)->count(),
            'queue_modified'     => $this->modifiedQuery('queue', $staff)->count(),
            'reportable_modified' => $staff && $this->license->hasFeature('reportable_queue') ? $this->modifiedQuery('reportable', $staff)->count() : 0,
            'active_bans'        => DB::table('ban_records')
                ->where('ban_scope', 'user')
                ->where('is_active', 1)
                ->where(function ($q) { $q->whereNull('expires_at')->orWhere('expires_at', '>', date('Y-m-d H:i:s')); })
                ->count(),
        ];

        // Advanced stats — gated da Pro feature 'advanced_stats'.
        // Se la feature manca, i campi sotto vengono omessi e la UI mostra
        // un overlay Pro sulla schermata Statistiche.
        if ($this->license->hasFeature('advanced_stats')) {
            // Una riga di log con stage `human` è una ESCALATION (l'AI passa la mano), non una decisione
            // umana. Qui «Umano» sono le sole righe su cui una persona ha deciso; «In attesa» le
            // escalation ancora aperte; le escalation già sostituite da una rivalutazione non contano.
            $byStage = DB::table('moderation_log')
                ->where('created_at', '>=', $since)
                ->selectRaw("CASE WHEN human_decision IS NOT NULL THEN 'human'
                                  WHEN stage = 'human' AND final_action = 'pending_human' THEN 'pending'
                                  WHEN stage = 'human' THEN NULL
                                  ELSE stage END AS st, COUNT(*) as count")
                ->groupBy('st')
                ->pluck('count', 'st')
                ->all();
            unset($byStage['']);

            // Pad by_stage con tutti gli stage noti a 0 così Haiku/Sonnet/Umano/Sistema
            // appaiono sempre nel chart anche quando non hanno hit.
            foreach (['haiku', 'sonnet', 'human', 'system', 'pending'] as $st) {
                if (!array_key_exists($st, $byStage)) {
                    $byStage[$st] = 0;
                }
            }

            // Revisione umana, per commento: quanti sono passati a una persona, e come hanno deciso
            // (l'ultima decisione per commento, presa nel periodo). Gli «incerti» sfociano qui.
            $escalated = (int) DB::table('moderation_log')
                ->where('created_at', '>=', $since)
                ->where(function ($q) {
                    $q->where(fn($w) => $w->where('stage', 'human')->whereNotNull('ai_decision'))
                      ->orWhere('final_action', 'pending_human')
                      ->orWhere(fn($w) => $w->whereIn('human_decision', ['allow', 'hide'])
                          ->where(fn($f) => $f->where('ai_fact_check_suggested', 1)->orWhere('ai_whataboutism_suggested', 1)));
                })
                ->distinct()->count('comment_id');
            $humanByDecision = DB::table('moderation_log as l')
                ->joinSub(
                    DB::table('moderation_log')->whereNotNull('human_decision')->where('human_decided_at', '>=', $since)
                        ->selectRaw('MAX(id) AS mid')->groupBy('comment_id'),
                    'm', 'm.mid', '=', 'l.id'
                )
                ->selectRaw('l.human_decision AS d, COUNT(*) AS n')->groupBy('l.human_decision')
                ->pluck('n', 'd')->all();
            $humanReview = [
                'escalated' => $escalated,
                'allow'     => (int) (($humanByDecision['allow'] ?? 0) + ($humanByDecision['unhide'] ?? 0)),
                'hide'      => (int) (($humanByDecision['hide'] ?? 0) + ($humanByDecision['keep_hidden'] ?? 0)),
                'pending'   => (int) $data['queue_pending'],
            ];

            $data += [
                'total_comments_30d' => DB::table('comments')->where('received_at', '>=', $since)->count(),
                'removed_30d'        => DB::table('comments')->where('status', 'removed')->where('processed_at', '>=', $since)->count(),
                'hidden_30d'         => DB::table('comments')->whereIn('status', $hiddenStatuses)->where('processed_at', '>=', $since)->count(),
                'approved_30d'       => DB::table('comments')->where('status', 'approved')->where('processed_at', '>=', $since)->count(),
                'by_stage'           => array_map('intval', $byStage),
                'human_review'       => $humanReview,
                'daily'              => $this->dailyTrend($hiddenStatuses),
                // Le escalation hanno stage `human` ma restano giudizi dell'AI («incerto»): vanno contate.
                'by_ai_decision'     => array_map('intval', DB::table('moderation_log')
                    ->where('created_at', '>=', $since)
                    ->where(fn($q) => $q->whereIn('stage', ['haiku', 'sonnet'])->orWhere('ai_decision', 'uncertain'))
                    ->selectRaw('ai_decision, COUNT(*) as count')
                    ->groupBy('ai_decision')
                    ->pluck('count', 'ai_decision')
                    ->all()),
                // Sonnet sub-calls: chiamate Sonnet che NON aggiornano lo stage
                // del log (perché il log porta lo stage della MODERAZIONE).
                'sonnet_subcalls' => [
                    'fact_check'   => DB::table('moderation_log')
                        ->where('created_at', '>=', $since)
                        ->whereNotNull('ai_fact_check_confidence')
                        ->count(),
                    'whataboutism' => DB::table('moderation_log')
                        ->where('created_at', '>=', $since)
                        ->whereNotNull('ai_whataboutism_confidence')
                        ->count(),
                ],
            ];
        }

        return $this->json($response, $data);
    }

    /**
     * Andamento giornaliero degli ultimi 30 giorni (oggi compreso) per il grafico a linee:
     * commenti ricevuti, nascosti (per giorno di arrivo, così il rapporto con i ricevuti è coerente),
     * passati alla revisione umana e decisioni umane (per giorno della decisione).
     * Ogni giorno è presente, anche a zero.
     *
     * @param list<string> $hiddenStatuses
     * @return list<array{date:string,received:int,hidden:int,escalated:int,human_allow:int,human_hide:int}>
     */
    private function dailyTrend(array $hiddenStatuses): array
    {
        $start = date('Y-m-d', strtotime('-29 days'));
        $from  = $start . ' 00:00:00';

        $received = DB::table('comments')->where('received_at', '>=', $from)
            ->selectRaw('DATE(received_at) AS d, COUNT(*) AS n')->groupBy('d')->pluck('n', 'd')->all();
        $hidden = DB::table('comments')->where('received_at', '>=', $from)->whereIn('status', $hiddenStatuses)
            ->selectRaw('DATE(received_at) AS d, COUNT(*) AS n')->groupBy('d')->pluck('n', 'd')->all();
        $escalated = DB::table('moderation_log')
            ->where('created_at', '>=', $from)
            ->where(function ($q) {
                $q->where(fn($w) => $w->where('stage', 'human')->whereNotNull('ai_decision'))
                  ->orWhere('final_action', 'pending_human')
                  ->orWhere(fn($w) => $w->whereIn('human_decision', ['allow', 'hide'])
                      ->where(fn($f) => $f->where('ai_fact_check_suggested', 1)->orWhere('ai_whataboutism_suggested', 1)));
            })
            ->selectRaw('DATE(created_at) AS d, COUNT(DISTINCT comment_id) AS n')->groupBy('d')->pluck('n', 'd')->all();

        $humanAllow = [];
        $humanHide  = [];
        $rows = DB::table('moderation_log')->whereNotNull('human_decision')->where('human_decided_at', '>=', $from)
            ->selectRaw('DATE(human_decided_at) AS d, human_decision AS h, COUNT(DISTINCT comment_id) AS n')
            ->groupBy('d', 'h')->get();
        foreach ($rows as $r) {
            $d = (string) $r->d;
            if (in_array($r->h, ['allow', 'unhide'], true))        $humanAllow[$d] = ($humanAllow[$d] ?? 0) + (int) $r->n;
            elseif (in_array($r->h, ['hide', 'keep_hidden'], true)) $humanHide[$d]  = ($humanHide[$d]  ?? 0) + (int) $r->n;
        }

        $out  = [];
        $base = new \DateTimeImmutable($start);
        for ($i = 0; $i < 30; $i++) {
            $d = $base->modify("+{$i} days")->format('Y-m-d');
            $out[] = [
                'date'        => $d,
                'received'    => (int) ($received[$d]   ?? 0),
                'hidden'      => (int) ($hidden[$d]     ?? 0),
                'escalated'   => (int) ($escalated[$d]  ?? 0),
                'human_allow' => (int) ($humanAllow[$d] ?? 0),
                'human_hide'  => (int) ($humanHide[$d]  ?? 0),
            ];
        }
        return $out;
    }

    // ── GET /api/learning-data  ─────────────────────────────────────
    /** Export human ban decisions for policy review / AI training. Admin only. */
    public function learningData(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        $data = (new BanService)->getHumanBanLearningData();
        return $this->json($response, ['data' => $data, 'count' => count($data)]);
    }

    // ── GET /api/bans  ──────────────────────────────────────────────
    /**
     * Active user bans with full profile summary.
     * Query params: limit, page, violations (1|2|3|4+|all)
     */
    public function banList(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->ban->cleanupExpiredBans();

        $params     = $request->getQueryParams();
        $limit      = min((int) ($params['limit'] ?? 25), 100);
        $page       = max(1, (int) ($params['page'] ?? 1));
        $violations = $params['violations'] ?? 'all';
        // Filtro per NUMERO DEL BAN (1°, 2°, 3°, 4°+): quanti ban ha avuto l'utente, come per
        // l'escalation della durata (countUserBans). Un utente bannato ha sempre più violazioni
        // della soglia, quindi filtrare per violazioni non permetteva di distinguere nulla.
        $banLevel   = trim((string) ($params['ban_level'] ?? 'all'));
        $levelSql   = "(SELECT COUNT(*) FROM ban_records bl WHERE bl.social_user_id = b.social_user_id "
                    . "AND bl.ban_scope = 'user' AND bl.ban_type != 'comment_removed')";

        $query = DB::table('ban_records as b')
            ->join('social_users as su', 'su.id', '=', 'b.social_user_id')
            ->leftJoin('connected_pages as cp', 'cp.id', '=', 'b.page_id')
            ->leftJoin('admin_users as au', 'au.id', '=', 'b.admin_user_id')
            ->leftJoin('comments as c', 'c.id', '=', 'b.trigger_comment_id')
            ->where('b.is_active', 1)
            ->where('b.ban_scope', 'user')
            ->where(function ($q) {
                $q->whereNull('b.expires_at')
                  ->orWhere('b.expires_at', '>', date('Y-m-d H:i:s'));
            });

        if ($violations !== 'all') {
            if ($violations === '4+') {
                $query->where('su.violation_count', '>=', 4);
            } else {
                $query->where('su.violation_count', (int) $violations);
            }
        }

        if ($banLevel !== 'all' && $banLevel !== '') {
            if ($banLevel === '4' || $banLevel === '4+') {
                $query->whereRaw("{$levelSql} >= 4");
            } else {
                $query->whereRaw("{$levelSql} = ?", [(int) $banLevel]);
            }
        }

        $total = (clone $query)->count();

        $items = $query
            ->select([
                'b.id as ban_id',
                'b.ban_type',
                'b.decided_by',
                'b.reason',
                'b.categories',
                'b.expires_at',
                'b.created_at as banned_at',
                'su.id as social_user_id',
                'su.platform_user_id',
                'su.display_name',
                'su.violation_count',
                'su.ban_status',
                'cp.page_name',
                'cp.page_id as facebook_page_id',
                'au.name as banned_by_name',
                'c.content as trigger_comment',
                'b.trigger_comment_id',
                DB::raw("{$levelSql} AS ban_level"),
            ])
            ->orderByDesc('su.violation_count')
            ->orderByDesc('b.created_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['categories']   = json_decode($arr['categories'] ?? '[]', true);
                $arr['is_permanent'] = is_null($arr['expires_at']);
                return $arr;
            })
            ->toArray();

        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            $triggers = array_filter(array_column($items, 'trigger_comment_id'));
            $visible  = $this->withoutReports(DB::table('comments')->whereIn('id', $triggers))->pluck('id')->all();
            foreach ($items as &$item) {
                if (!in_array($item['trigger_comment_id'], $visible, false)) $item['trigger_comment'] = null;
            }
            unset($item);
        }
        $items = $this->maskUserNames($request, $items);
        return $this->json($response, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'items'    => $items,
        ]);
    }

    // ── GET /api/bans/history  ───────────────────────────────────────
    /** Full ban history including lifted bans, paginated. */
    public function banHistory(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $limit  = min((int) ($params['limit'] ?? 25), 100);
        $page   = max(1, (int) ($params['page'] ?? 1));

        $total = DB::table('ban_records')->where('ban_scope', 'user')->count();

        $items = DB::table('ban_records as b')
            ->join('social_users as su', 'su.id', '=', 'b.social_user_id')
            ->leftJoin('connected_pages as cp', 'cp.id', '=', 'b.page_id')
            ->leftJoin('admin_users as au', 'au.id', '=', 'b.admin_user_id')
            ->where('b.ban_scope', 'user')
            ->select([
                'b.id as ban_id', 'b.ban_type', 'b.decided_by', 'b.reason',
                'b.categories', 'b.expires_at', 'b.is_active', 'b.created_at as banned_at',
                'su.id as social_user_id', 'su.display_name', 'su.violation_count',
                'cp.page_name', 'au.name as banned_by_name',
            ])
            ->orderByDesc('b.created_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['categories'] = json_decode($arr['categories'] ?? '[]', true);
                return $arr;
            })
            ->toArray();

        $items = $this->maskUserNames($request, $items);
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── GET /api/bans/comments  ──────────────────────────────────────
    /**
     * All removed comments (AI + human) with full moderation context.
     * Query params: limit, page, decided_by (ai|human|all), page_id
     */
    public function bannedComments(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->allowTagNames($request);
        $params     = $request->getQueryParams();
        $limit      = min((int) ($params['limit'] ?? 25), 100);
        $page       = max(1, (int) ($params['page'] ?? 1));
        $decidedBy  = $params['decided_by'] ?? 'all';
        $pageFilter = (int) ($params['page_id'] ?? 0);
        $signal     = $params['signal']     ?? 'all';
        $category   = $params['category']   ?? '';

        $query = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            ->where('c.status', 'removed');
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            $this->withoutReports($query, 'c');
        }

        if ($decidedBy === 'ai') {
            $query->whereIn('ml.stage', ['haiku', 'sonnet']);
        } elseif ($decidedBy === 'human') {
            $query->where('ml.stage', 'human');
        }

        if ($pageFilter > 0) {
            $query->where('c.page_id', $pageFilter);
        }

        if ($signal === 'fact_check') {
            $query->where('ml.ai_fact_check_suggested', 1);
        } elseif ($signal === 'whataboutism') {
            $query->where('ml.ai_whataboutism_suggested', 1);
        } elseif ($signal === 'any') {
            $query->where(function ($q) {
                $q->where('ml.ai_fact_check_suggested', 1)
                  ->orWhere('ml.ai_whataboutism_suggested', 1);
            });
        } elseif ($signal === 'none') {
            $query->where('ml.ai_fact_check_suggested', 0)
                  ->where('ml.ai_whataboutism_suggested', 0);
        }

        if ($category !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $category) === 1) {
            $query->whereRaw('JSON_CONTAINS(ml.ai_categories, ?)', [json_encode($category)]);
        }

        $total = (clone $query)->count();

        $items = $query
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.processed_at', 'c.is_dev',
                'c.platform_comment_id', 'c.platform_post_id',
                'su.id as social_user_id', 'su.display_name', 'su.violation_count', 'su.ban_status',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.stage as ai_stage', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.human_decision', 'ml.human_note', 'ml.human_decided_at',
                'ml.ai_fact_check_suggested', 'ml.ai_fact_check_confidence',
                'ml.ai_whataboutism_suggested', 'ml.ai_whataboutism_confidence',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS decided_by_name"),
            ])
            ->orderByDesc('c.processed_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                $arr['decided_by']    = $arr['human_decision'] ? 'human' : 'ai';
                return $arr;
            })
            ->toArray();

        $items = $this->maskUserNames($request, $this->stripModeratorNames($request, $items));
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── GET /api/bans/stats  ─────────────────────────────────────────
    /** Aggregate stats for ban dashboard charts (Pro feature: advanced_stats). */
    public function banStats(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        if (!$this->license->hasFeature('advanced_stats')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'advanced_stats'], 403);
        }

        $this->ban->cleanupExpiredBans();

        $since = date('Y-m-d H:i:s', strtotime('-30 days'));

        $byType = DB::table('ban_records')
            ->where('ban_scope', 'user')->where('is_active', 1)
            ->selectRaw('ban_type, COUNT(*) as count')->groupBy('ban_type')
            ->pluck('count', 'ban_type');

        // Flatten JSON categories from moderation_log into a frequency map.
        // Negative outcomes in this app are 'hidden' (comments are hidden, not
        // deleted) — include both so the breakdown isn't always empty.
        $categoryRows = DB::table('moderation_log')
            ->where('created_at', '>=', $since)
            ->whereIn('final_action', ['removed', 'hidden'])
            ->whereNotNull('ai_categories')
            ->pluck('ai_categories');

        $byCat = [];
        foreach ($categoryRows as $json) {
            foreach (json_decode($json, true) ?? [] as $cat) {
                $byCat[$cat] = ($byCat[$cat] ?? 0) + 1;
            }
        }
        arsort($byCat);

        $byDecider = DB::table('moderation_log')
            ->where('created_at', '>=', $since)->whereIn('final_action', ['removed', 'hidden'])
            ->selectRaw("SUM(CASE WHEN stage IN ('haiku','sonnet') THEN 1 ELSE 0 END) as ai,
                         SUM(CASE WHEN stage = 'human' THEN 1 ELSE 0 END) as human")
            ->first();

        $byPage = DB::table('ban_records as b')
            ->join('connected_pages as cp', 'cp.id', '=', 'b.page_id')
            ->where('b.ban_scope', 'user')->where('b.is_active', 1)
            ->selectRaw('cp.page_name, COUNT(*) as count')->groupBy('cp.page_name')
            ->pluck('count', 'page_name');

        $trend = DB::table('comments')
            ->where('status', 'removed')
            ->where('processed_at', '>=', date('Y-m-d H:i:s', strtotime('-14 days')))
            ->selectRaw('DATE(processed_at) as day, COUNT(*) as count')
            ->groupBy('day')->orderBy('day')
            ->pluck('count', 'day');

        return $this->json($response, [
            'active_bans_by_type' => $byType,
            'removed_by_category' => $byCat,
            'removed_by_decider'  => [
                'ai'    => (int) ($byDecider->ai    ?? 0),
                'human' => (int) ($byDecider->human ?? 0),
            ],
            'active_bans_by_page' => $byPage,
            'removal_trend_14d'   => $trend,
        ]);
    }

    // ── GET /api/bans/{id}/comments  ────────────────────────────────
    /**
     * Commenti segnalati di un utente (drill-down "storico"): nascosti (anche segnalabili,
     * in ricorso o segnalati alle autorità), eventuali rimossi e quelli ancora in coda.
     *
     * @param array<string,string> $args
     */
    public function userBannedComments(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $this->allowTagNames($request);
        $userId = (int) $args['id'];
        $user   = DB::table('social_users')->find($userId);

        if (!$user) {
            return $this->json($response, ['error' => 'User not found'], 404);
        }

        $base = DB::table('comments as c');
        if (!$this->isStaff($request->getAttribute('auth_user'))) {
            $this->withoutReports($base, 'c');
        }
        $comments = $base
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            ->where('c.social_user_id', $userId)
            ->whereIn('c.status', ['hidden', 'hidden_reportable', 'appeal_pending', 'reported_legal', 'removed', 'escalated_human'])
            ->select([
                'c.id', 'c.content', 'c.status', 'c.received_at', 'cp.page_name',
                'ml.stage as ai_stage', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.human_decision', 'ml.human_note',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS decided_by_name"),
            ])
            ->orderByDesc('c.received_at')
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                // Nome solo se ha deciso un umano (human_user_id valorizzato)
                $arr['decided_by_human'] = !is_null($arr['decided_by_name']);
                return $arr;
            })
            ->toArray();

        $comments = $this->maskUserNames($request, $this->stripModeratorNames($request, $comments));
        return $this->json($response, [
            'user'     => $this->maskUserNames($request, [(array) $user])[0],
            'comments' => $comments,
            'total'    => count($comments),
        ]);
    }

    // ── Dev mode helper ────────────────────────────────────────────
    private function isDevMode(): bool
    {
        try {
            $val = DB::table('app_settings')->where('key', 'dev_mode')->value('value');
            return (bool)(int)($val ?? '0');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── GET /api/settings  ──────────────────────────────────────────
    /**
     * Returns current runtime settings (DB overrides take precedence over .env).
     * Admins receive the full settings payload.
     * Moderators receive only the fields needed to render the dashboard correctly.
     */
    public function getSettings(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth    = $request->getAttribute('auth_user');
        $isAdmin = ($auth->role ?? '') === 'admin';

        $rows = DB::table('app_settings')
            ->pluck('value', 'key')
            ->toArray();

        $defaults = [
            'haiku_confidence_threshold'   => $_ENV['HAIKU_CONFIDENCE_THRESHOLD']  ?? '0.80',
            'sonnet_confidence_threshold'  => $_ENV['SONNET_CONFIDENCE_THRESHOLD'] ?? '0.70',
            'recidivism_comment_ban_limit' => $_ENV['RECIDIVISM_COMMENT_BAN_LIMIT'] ?? '3',
            'dev_mode'                     => '0',
            'reason_max_words'             => '40',
            'removal_reply_enabled'        => '1',
            // Costo medio stimato sulla pagina pubblica del prompt (spento di default)
            'public_cost_enabled'          => '0',
            // Modelli e ragionamento AI (vuoto = predefinito / .env)
            'ai_model_fast'                => '',
            'ai_model_deep'                => '',
            'ai_effort_fast'               => 'medium',
            'ai_effort_deep'               => 'medium',
            // Cache del prompt AI (Enterprise): spenta di default, durata 5 minuti o 1 ora
            'ai_prompt_cache'              => '0',
            'ai_prompt_cache_ttl'          => '5m',
            'removal_reply_template'       => 'Ciao @{nome}, il tuo commento è stato rimosso perché {reason}.',
            // Hide reply templates (PRO)
            'hide_reply_template'            => 'Ciao {nome}, il tuo commento è stato temporaneamente nascosto perché {reason}.\n\nSe ritieni che ci sia un errore, puoi richiedere una revisione: {appeal_url}',
            'hide_reportable_reply_template' => 'Ciao {nome}, il tuo commento è stato temporaneamente nascosto perché {reason}.\n\n⚠️ Il contenuto è stato segnalato per valutazione legale da parte della redazione.\n\nSe ritieni che ci sia un errore, puoi richiedere una revisione: {appeal_url}',
            'ban_warning_template'           => "Ciao {nome}, ti informiamo che ulteriori violazioni comporteranno una sospensione temporanea dalla pagina.",
            'ban_notification_template'      => "Ciao {nome}, il tuo account è stato temporaneamente sospeso dalla pagina per {durata}.\n\nPotrai tornare a commentare il {scadenza}.",
            'banned_user_hide_template'      => "Ciao {nome}, questo commento è stato nascosto perché il tuo account è attualmente sospeso dalla pagina.\n\nPotrai tornare a commentare il {scadenza}.",
            // Data retention (PRO — 0 = disabled)
            'data_retention_days'          => '0',
            // Violation/ban identity retention (PRO — 0 = falls back to data_retention_days)
            'violation_retention_days'     => '0',
            // Segnalazioni: più lunga, mai sotto quella delle violazioni
            'reportable_retention_days'    => (string) RetentionService::DEFAULT_REPORTABLE_DAYS,
            // Funzioni AI accese/spente (interruttori globali, accese di default)
            'fact_check_enabled'           => '1',
            'whataboutism_enabled'         => '1',
            'editorial_review_enabled'     => '1',
            // Filtri prima dell'AI: commenti di sole emoji innocue approvati senza AI (acceso di default)
            'emoji_filter_enabled'         => '1',
            // Contesto del post per l'AI (PRO post_context — attivo di default)
            'post_context_enabled'         => '1',
            // Inizio del post accanto ai commenti in coda (parole, 0 = non mostrare)
            'queue_post_excerpt_words'     => (string) PostExcerptService::DEFAULT_WORDS,
            // Rianalisi commenti modificati (PRO edit_recheck)
            'edit_recheck_enabled'         => '1',
            'edit_recheck_delay_min'       => '5',
            'edit_recheck_approved'        => '1',
            'edit_recheck_queue'           => '1',
            'edit_recheck_action'          => 'hide',
            // Ban escalation levels
            'ban_level_1_hours'            => '1',
            'ban_level_2_days'             => '7',
            'ban_level_3_days'             => '30',
            // Timezone
            'app_timezone'                 => $_ENV['APP_TIMEZONE'] ?? 'Europe/Rome',
            // Privacy policy — shown in public/privacy.php
            'app_url'                      => $_ENV['APP_URL'] ?? '',
            'privacy_org_name'             => '',
            'privacy_org_address'          => '',
            'privacy_org_email'            => '',
            'privacy_org_country'          => '',
            'privacy_policy_date'          => implode(' / ', \ModerationHub\PrivacyPolicy::dates()),
            'privacy_supervisory_authority'=> '',
        ];

        $merged = array_merge($defaults, $rows);
        $merged['dev_mode']              = (bool)(int)($merged['dev_mode'] ?? 0);
        $merged['reason_max_words']      = (int)($merged['reason_max_words'] ?? 40);
        $merged['removal_reply_enabled'] = (bool)(int)($merged['removal_reply_enabled'] ?? 1);
        $merged['public_cost_enabled']   = (bool)(int)($merged['public_cost_enabled'] ?? 0);
        $merged['ai_prompt_cache']       = (bool)(int)($merged['ai_prompt_cache'] ?? 0);
        foreach (['fact_check_enabled', 'whataboutism_enabled', 'editorial_review_enabled'] as $sw) {
            $merged[$sw] = (bool)(int)($merged[$sw] ?? 1);
        }
        $merged['fact_check_available']   = $this->license->hasFeature('fact_check');
        $merged['whataboutism_available'] = $this->license->hasFeature('whataboutism');
        $merged['ai_prompt_cache_ttl']   = in_array($merged['ai_prompt_cache_ttl'] ?? '', \ModerationHub\Services\ClaudeService::CACHE_TTLS, true) ? $merged['ai_prompt_cache_ttl'] : '5m';
        $merged['prompt_cache_available'] = $this->license->canUsePromptCache();
        // Valori in uso quando il campo è vuoto (per mostrarli in dashboard)
        $merged['ai_model_fast_default'] = ($_ENV['CLAUDE_MODEL_FAST'] ?? '') ?: \ModerationHub\Services\ClaudeService::DEFAULT_MODEL_FAST;
        $merged['ai_model_deep_default'] = ($_ENV['CLAUDE_MODEL_DEEP'] ?? '') ?: \ModerationHub\Services\ClaudeService::DEFAULT_MODEL_DEEP;
        $merged['data_retention_days']      = (int)($merged['data_retention_days'] ?? 0);
        $merged['violation_retention_days'] = (int)($merged['violation_retention_days'] ?? 0);
        $merged['reportable_retention_days'] = (int)($merged['reportable_retention_days'] ?? RetentionService::DEFAULT_REPORTABLE_DAYS);
        $merged['post_context_enabled']     = (bool)(int)($merged['post_context_enabled'] ?? 1);
        $merged['emoji_filter_enabled']     = (bool)(int)($merged['emoji_filter_enabled'] ?? 1);
        $merged['emoji_filter_blacklist']   = \ModerationHub\Services\ModerationService::flaggedEmoji();
        $merged['queue_post_excerpt_words'] = PostExcerptService::normalizeWords($merged['queue_post_excerpt_words'] ?? null);
        $merged['edit_recheck_enabled']     = (bool)(int)($merged['edit_recheck_enabled'] ?? 1);
        $merged['edit_recheck_delay_min']   = max(1, min(60, (int)($merged['edit_recheck_delay_min'] ?? 5)));
        $merged['edit_recheck_approved']    = (bool)(int)($merged['edit_recheck_approved'] ?? 1);
        $merged['edit_recheck_queue']       = (bool)(int)($merged['edit_recheck_queue'] ?? 1);
        $merged['edit_recheck_action']      = ($merged['edit_recheck_action'] ?? 'hide') === 'queue' ? 'queue' : 'hide';

        $merged['app_url'] = AppUrl::clean($merged['app_url'] ?? '');

        // Moderators only receive the fields the dashboard strictly needs to function.
        if (!$isAdmin) {
            return $this->json($response, [
                'dev_mode'              => $merged['dev_mode'],
                'removal_reply_enabled' => $merged['removal_reply_enabled'],
                'app_timezone'          => $merged['app_timezone'],
                'role'                  => $auth->role ?? 'moderator',
            ]);
        }

        // Mask the Anthropic API key: expose only the first 10 chars
        $rawKey = $_ENV['ANTHROPIC_API_KEY'] ?? '';
        $merged['anthropic_api_key_set']    = $rawKey !== '';
        $merged['anthropic_api_key_masked'] = $rawKey !== ''
            ? substr($rawKey, 0, 10) . '…****'
            : '';

        // Append license status for admin (no key exposed)
        $licenseStatus = $this->license->getStatus();

        return $this->json($response, array_merge($merged, [
            'role'    => 'admin',
            'license' => [
                'is_pro'            => $licenseStatus['is_pro'],
                'status'            => $licenseStatus['status'],
                'plan'              => $licenseStatus['plan'],
                'features'          => $licenseStatus['features'],
                'features_display'  => $licenseStatus['features_display'],
                'expires_at'        => $licenseStatus['expires_at'],
                'offline_mode'      => $licenseStatus['offline_mode'],
                'external_disabled' => $licenseStatus['external_disabled'] ?? false,
            ],
        ]));
    }

    // ── PUT /api/settings  ──────────────────────────────────────────
    /** Update runtime settings (admin only). Values are validated before saving. */
    public function updateSettings(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        $body  = (array) $request->getParsedBody();
        $isPro = $this->license->isPro();

        // ── FREE fields — always editable ───────────────────────────
        $allowed = [
            'haiku_confidence_threshold'   => fn($v) => max(0.01, min(1.0, (float) $v)),
            'sonnet_confidence_threshold'  => fn($v) => max(0.01, min(1.0, (float) $v)),
            'recidivism_comment_ban_limit' => fn($v) => max(1, (int) $v),
            'dev_mode'                     => fn($v) => $v ? '1' : '0',
            'reason_max_words'             => fn($v) => (string) max(10, min(200, (int) $v)),
            'queue_post_excerpt_words'     => fn($v) => (string) max(0, min(PostExcerptService::MAX_WORDS, (int) $v)),
            'removal_reply_enabled'        => fn($v) => $v ? '1' : '0',
            'public_cost_enabled'          => fn($v) => $v ? '1' : '0',
            // Modelli e ragionamento AI — liberi per tutte le licenze
            'ai_model_fast'                => fn($v) => preg_match('/^claude-[a-z0-9][a-z0-9.\-]{2,60}$/', trim((string) $v)) ? trim((string) $v) : '',
            'ai_model_deep'                => fn($v) => preg_match('/^claude-[a-z0-9][a-z0-9.\-]{2,60}$/', trim((string) $v)) ? trim((string) $v) : '',
            'ai_effort_fast'               => fn($v) => in_array($v, \ModerationHub\Services\ClaudeService::EFFORT_LEVELS, true) ? $v : 'medium',
            'ai_effort_deep'               => fn($v) => in_array($v, \ModerationHub\Services\ClaudeService::EFFORT_LEVELS, true) ? $v : 'medium',
            'ai_prompt_cache'              => fn($v) => $v ? '1' : '0',
            // Funzioni AI: spegnerle vale per tutte le licenze
            'fact_check_enabled'           => fn($v) => $v ? '1' : '0',
            'whataboutism_enabled'         => fn($v) => $v ? '1' : '0',
            'editorial_review_enabled'     => fn($v) => $v ? '1' : '0',
            // Filtri prima dell'AI
            'emoji_filter_enabled'         => fn($v) => $v ? '1' : '0',
            'ai_prompt_cache_ttl'          => fn($v) => in_array($v, \ModerationHub\Services\ClaudeService::CACHE_TTLS, true) ? $v : '5m',
            'removal_reply_template'       => fn($v) => mb_substr(trim((string) $v), 0, 512),
            // Ban escalation
            'ban_level_1_hours'            => fn($v) => (string) max(1, (int) $v),
            'ban_level_2_days'             => fn($v) => (string) max(1, (int) $v),
            'ban_level_3_days'             => fn($v) => (string) max(1, (int) $v),
            // Timezone
            'app_timezone'                 => function ($v) {
                $tz = trim((string) $v);
                return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'Europe/Rome';
            },
            // Privacy policy
            'app_url'                      => fn($v) => AppUrl::clean($v),
            'privacy_org_name'             => fn($v) => mb_substr(trim((string) $v), 0, 255),
            'privacy_org_address'          => fn($v) => mb_substr(trim((string) $v), 0, 512),
            'privacy_org_email'            => function ($v) {
                $email = trim((string) $v);
                return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
            },
            'privacy_org_country'          => fn($v) => mb_substr(trim((string) $v), 0, 255),
            'privacy_policy_date'          => fn($v) => mb_substr(trim((string) $v), 0, 100),
            'privacy_supervisory_authority'=> fn($v) => mb_substr(trim((string) $v), 0, 512),
        ];

        // ── PRO-only fields — gated behind license ───────────────────
        $proFields = [
            // feature: templates
            'hide_reply_template'                => fn($v) => mb_substr(trim((string) $v), 0, 1024),
            'hide_reportable_reply_template'     => fn($v) => mb_substr(trim((string) $v), 0, 1024),
            'ban_warning_template'               => fn($v) => mb_substr(trim((string) $v), 0, 1024),
            'ban_notification_template'          => fn($v) => mb_substr(trim((string) $v), 0, 1024),
            'banned_user_hide_template'          => fn($v) => mb_substr(trim((string) $v), 0, 1024),
            // feature: data_retention
            'data_retention_days'                => fn($v) => (string) max(0, (int) $v),
            'violation_retention_days'           => fn($v) => (string) max(0, (int) $v),
            'reportable_retention_days'          => fn($v) => (string) max(0, (int) $v),
            // feature: fact_check
            'fact_check_auto_publish_threshold'  => fn($v) => (string) max(0.5, min(1.0, (float) $v)),
            // feature: post_context
            'post_context_enabled'               => fn($v) => $v ? '1' : '0',
            // feature: edit_recheck
            'edit_recheck_enabled'               => fn($v) => $v ? '1' : '0',
            'edit_recheck_delay_min'             => fn($v) => (string) max(1, min(60, (int) $v)),
            'edit_recheck_approved'              => fn($v) => $v ? '1' : '0',
            'edit_recheck_queue'                 => fn($v) => $v ? '1' : '0',
            'edit_recheck_action'                => fn($v) => $v === 'queue' ? 'queue' : 'hide',
        ];

        // Check if any Pro field was sent without a Pro license
        $proFieldsRequested = array_intersect_key($body, $proFields);
        if (!empty($proFieldsRequested) && !$isPro) {
            return $this->json($response, [
                'error'    => 'Pro license required to modify these settings',
                'fields'   => array_keys($proFieldsRequested),
                'is_pro'   => false,
            ], 403);
        }

        // Merge Pro fields into allowed list when licensed
        if ($isPro) {
            $allowed = array_merge($allowed, $proFields);
        }

        // URL non valido: si rifiuta tutto prima di salvare qualunque campo (vuoto = nessun URL)
        $rawUrl = $body['app_url'] ?? '';
        if (AppUrl::clean($rawUrl) === '' && (!is_string($rawUrl) || trim($rawUrl) !== '')) {
            return $this->json($response, [
                'error' => 'URL installazione non valido: serve un indirizzo http:// o https://.',
                'code'  => 'invalid_app_url',
            ], 422);
        }

        $saved = [];
        $auditChanges = [];
        foreach ($allowed as $key => $sanitize) {
            if (!array_key_exists($key, $body)) continue;
            $value = (string) $sanitize($body[$key]);
            $old   = (string) (DB::table('app_settings')->where('key', $key)->value('value') ?? '');
            if ($old !== $value) {
                $secret = (bool) preg_match('/(secret|token|key|password)/i', (string) $key);
                $auditChanges[$key] = $secret ? ['***', '***'] : [mb_substr($old, 0, 300), mb_substr($value, 0, 300)];
            }
            DB::table('app_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_by' => $auth->sub, 'updated_at' => date('Y-m-d H:i:s')]
            );
            $saved[$key] = $value;
        }

        // Apply timezone immediately if changed (no restart required)
        if (isset($saved['app_timezone'])) {
            date_default_timezone_set($saved['app_timezone']);
        }

        // Anthropic API key — written to .env, never stored in DB
        if (array_key_exists('anthropic_api_key', $body)) {
            $newKey = trim((string) $body['anthropic_api_key']);
            if ($newKey !== '') {
                if (!str_starts_with($newKey, 'sk-ant-')) {
                    return $this->json($response, ['error' => 'Chiave Anthropic non valida (deve iniziare con sk-ant-).'], 422);
                }
                $this->writeEnvKey('ANTHROPIC_API_KEY', $newKey);
                $saved['anthropic_api_key_masked'] = substr($newKey, 0, 10) . '…****';
                $auditChanges['anthropic_api_key'] = ['***', '***'];
            }
        }

        if ($auditChanges !== []) {
            AuditService::log($auth, 'settings.update', ['details' => ['changed' => $auditChanges]]);
        }

        return $this->json($response, ['saved' => true, 'settings' => $saved]);
    }

    // ── GET /api/comments/approved  ─────────────────────────────────
    /**
     * All approved comments (AI + human) with full moderation context.
     * Query params: limit, page, decided_by (ai|human|all)
     */
    public function approvedComments(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $this->allowTagNames($request);
        $params    = $request->getQueryParams();
        $limit     = min((int) ($params['limit'] ?? 25), 100);
        $page      = max(1, (int) ($params['page'] ?? 1));
        $decidedBy = $params['decided_by'] ?? 'all';
        $signal    = $params['signal']     ?? 'all'; // all|fact_check|whataboutism|any|none
        $category  = $params['category']   ?? '';   // categoria AI da filtrare (vuoto = nessun filtro)

        $query = DB::table('comments as c')
            ->join('social_users as su', 'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp', 'cp.id', '=', 'c.page_id')
            ->leftJoin('moderation_log as ml', function ($join) {
                $join->on('ml.comment_id', '=', 'c.id')
                     ->whereRaw("ml.id = (SELECT MAX(id) FROM moderation_log WHERE comment_id = c.id AND COALESCE(final_action, '') <> 'comment_edited')");
            })
            ->leftJoin('admin_users as au', 'au.id', '=', 'ml.human_user_id')
            ->where('c.status', 'approved');

        if ($decidedBy === 'ai') {
            $query->whereIn('ml.stage', ['haiku', 'sonnet'])->whereNull('ml.human_decision');
        } elseif ($decidedBy === 'human') {
            $query->where('ml.human_decision', 'allow');
        }

        if ($signal === 'fact_check') {
            $query->where('ml.ai_fact_check_suggested', 1);
        } elseif ($signal === 'whataboutism') {
            $query->where('ml.ai_whataboutism_suggested', 1);
        } elseif ($signal === 'any') {
            $query->where(function ($q) {
                $q->where('ml.ai_fact_check_suggested', 1)
                  ->orWhere('ml.ai_whataboutism_suggested', 1);
            });
        } elseif ($signal === 'none') {
            $query->where('ml.ai_fact_check_suggested', 0)
                  ->where('ml.ai_whataboutism_suggested', 0);
        }

        // Filtro categoria AI via JSON_CONTAINS (MySQL 5.7+ / MariaDB 10.2.3+).
        // Sanitizziamo la stringa: solo categorie alfanumeriche+underscore così
        // l'input non può iniettare JSON o caratteri di escape.
        if ($category !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $category) === 1) {
            $query->whereRaw('JSON_CONTAINS(ml.ai_categories, ?)', [json_encode($category)]);
        }

        $total = (clone $query)->count();

        $items = $query
            ->select([
                'c.id', 'c.content', 'c.received_at', 'c.processed_at', 'c.is_dev',
                'c.platform_comment_id', 'c.platform_post_id',
                'su.id as social_user_id', 'su.display_name', 'su.violation_count',
                'cp.page_name', 'cp.page_id as facebook_page_id',
                'ml.stage as ai_stage', 'ml.ai_decision', 'ml.ai_confidence',
                'ml.ai_reason', 'ml.ai_categories', 'ml.ai_severity',
                'ml.human_decision', 'ml.human_note', 'ml.human_decided_at',
                'ml.final_action',
                'ml.ai_fact_check_suggested', 'ml.ai_fact_check_confidence',
                'ml.ai_whataboutism_suggested', 'ml.ai_whataboutism_confidence',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS decided_by_name"),
            ])
            ->orderByDesc('c.processed_at')
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $arr = (array) $row;
                $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
                $arr['decided_by']    = match(true) {
                    $arr['final_action'] === 'auto_fact_checked'         => 'ai_fact_check',
                    $arr['final_action'] === 'auto_whataboutism_replied' => 'ai_whataboutism',
                    $arr['human_decision'] === 'allow'                   => 'human',
                    default                                              => 'ai',
                };
                return $arr;
            })
            ->toArray();

        $items = $this->maskUserNames($request, $this->stripModeratorNames($request, $items));
        return $this->json($response, compact('total', 'page', 'items') + ['per_page' => $limit]);
    }

    // ── GET /api/export/moderation-log  ────────────────────────────
    /**
     * Export moderation log as CSV or JSON (PRO feature).
     * Query params:
     *   format    csv | json (default: csv)
     *   from      YYYY-MM-DD (optional)
     *   to        YYYY-MM-DD (optional)
     *   page_id   int (optional, filter by connected page)
     *   decision  allow|remove|hide|uncertain|reportable (optional)
     */
    public function exportModerationLog(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin or supervisor required'], 403);
        }

        if (!$this->license->hasFeature('export_log')) {
            return $this->json($response, ['error' => 'Pro license required', 'feature' => 'export_log'], 403);
        }

        $params   = $request->getQueryParams();
        $format   = in_array($params['format'] ?? 'csv', ['csv', 'json'], true) ? ($params['format'] ?? 'csv') : 'csv';
        $from     = $params['from']     ?? null;
        $to       = $params['to']       ?? null;
        $pageId   = isset($params['page_id']) ? (int) $params['page_id'] : null;
        $decision = $params['decision'] ?? null;

        $query = DB::table('moderation_log as ml')
            ->join('comments as c',       'c.id',  '=', 'ml.comment_id')
            ->join('social_users as su',  'su.id', '=', 'c.social_user_id')
            ->join('connected_pages as cp','cp.id','=', 'c.page_id')
            ->join('policies as p',       'p.id',  '=', 'ml.policy_id')
            ->leftJoin('admin_users as au','au.id', '=', 'ml.human_user_id')
            ->select([
                'ml.id as log_id',
                'ml.stage',
                'ml.ai_decision',
                'ml.ai_confidence',
                'ml.ai_reason',
                'ml.ai_categories',
                'ml.ai_severity',
                'ml.human_decision',
                'ml.human_note',
                'ml.human_decided_at',
                'ml.final_action',
                'ml.ai_model',
                'ml.ai_latency_ms',
                'ml.ai_fact_check_suggested',
                'ml.ai_fact_check_confidence',
                'ml.ai_whataboutism_suggested',
                'ml.ai_whataboutism_confidence',
                'ml.created_at as moderated_at',
                'c.id as comment_id',
                'c.content as comment_text',
                'c.received_at',
                'c.platform_comment_id',
                'su.display_name as commenter_name',
                'su.platform_user_id',
                'su.violation_count',
                'cp.page_name',
                'cp.page_id as facebook_page_id',
                'p.name as policy_name',
                'p.version as policy_version',
                DB::raw("COALESCE(NULLIF(TRIM(au.name), ''), au.email) AS reviewed_by"),
            ]);

        if ($from)     $query->where('ml.created_at', '>=', $from . ' 00:00:00');
        if ($to)       $query->where('ml.created_at', '<=', $to   . ' 23:59:59');
        if ($pageId)   $query->where('c.page_id', $pageId);
        if ($decision) $query->where('ml.ai_decision', $decision);

        // Solo gli admin vedono CHI ha deciso: per i supervisori la colonna resta vuota
        // (il middleware di redazione non tocca il CSV, quindi lo si fa qui).
        $showActors = ($auth->role ?? '') === 'admin';

        $rows = $query->orderByDesc('ml.created_at')->get()->map(function ($row) use ($showActors) {
            $arr = (array) $row;
            if (!$showActors) {
                $arr['reviewed_by'] = null;
            }
            $arr['ai_categories'] = json_decode($arr['ai_categories'] ?? '[]', true);
            if (is_array($arr['ai_categories'])) {
                $arr['ai_categories'] = implode(';', $arr['ai_categories']);
            }
            return $arr;
        })->toArray();

        $filename = 'moderation-log-' . date('Y-m-d');

        if ($format === 'json') {
            $body = (string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $response->getBody()->write($body);
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}.json\"")
                ->withStatus(200);
        }

        // CSV output
        $csv = '';
        if (!empty($rows)) {
            $csv = Csv::line(array_keys($rows[0]), ',');
            foreach ($rows as $row) {
                $csv .= Csv::line($row, ',');
            }
        }

        $response->getBody()->write($csv);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}.csv\"")
            ->withStatus(200);
    }

    // ── GET /api/registro-trattamenti  ──────────────────────────────
    /**
     * Genera il Registro dei Trattamenti ai sensi dell'art. 30 GDPR.
     * Admin only. Restituisce HTML scaricabile come documento.
     * Tutti i dati sono letti dal DB in tempo reale.
     */
    public function registroTrattamenti(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        // Leggi settings
        $settings = DB::table('app_settings')->pluck('value', 'key')->toArray();
        $orgName    = $settings['privacy_org_name']    ?? '[Titolare non configurato]';
        $orgAddress = $settings['privacy_org_address'] ?? '[Indirizzo non configurato]';
        $orgEmail   = $settings['privacy_org_email']   ?? '[Email non configurata]';
        $appUrl     = AppUrl::clean($settings['app_url'] ?? '');
        $today      = date('d/m/Y');
        $retentionDays = (int) ($settings['data_retention_days'] ?? 0);
        $violationRetentionDaysRaw = (int) ($settings['violation_retention_days'] ?? 0);
        $violationRetentionDays = $violationRetentionDaysRaw > 0 ? $violationRetentionDaysRaw : $retentionDays;
        $reportableRetentionDays = RetentionService::windows()['reportable'];

        // Conta record per contesto
        $totComments = DB::table('comments')->count();
        $totUsers    = DB::table('social_users')->count();
        $totBans     = DB::table('ban_records')->where('is_active', 1)->count();
        $totPages    = DB::table('connected_pages')->where('is_active', 1)->count();
        $totAdmins   = DB::table('admin_users')->where('is_active', 1)->count();

        // Policy attiva
        $policy = DB::table('policies')->where('is_active', 1)->first();
        $policyName = $policy ? "{$policy->name} v{$policy->version}" : 'N/D';

        $vars = compact(
            'orgName','orgAddress','orgEmail','appUrl','today',
            'retentionDays','violationRetentionDays','reportableRetentionDays',
            'totComments','totUsers','totBans','totPages','totAdmins',
            'policyName'
        );

        ob_start();
        extract($vars);
        require __DIR__ . '/../../public/registro.php';
        $html = (string) ob_get_clean();

        $response->getBody()->write($html);
        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Disposition', 'inline; filename="registro-trattamenti-' . date('Y-m-d') . '.html"')
            ->withStatus(200);
    }

    // ── GET /api/dpia  ──────────────────────────────────────────────
    /**
     * Genera la DPIA (Valutazione d'Impatto) ai sensi dell'art. 35 GDPR.
     * Admin only. Restituisce HTML scaricabile come documento.
     */
    public function exportDpia(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        $settings = DB::table('app_settings')->pluck('value', 'key')->toArray();
        $orgName    = $settings['privacy_org_name']    ?? '[Titolare non configurato]';
        $orgAddress = $settings['privacy_org_address'] ?? '[Indirizzo non configurato]';
        $orgEmail   = $settings['privacy_org_email']   ?? '[Email non configurata]';
        $orgCountry = $settings['privacy_org_country'] ?? '[Paese non configurato]';
        $supervisory = $settings['privacy_supervisory_authority'] ?? '[Autorità non configurata]';
        $appUrl     = AppUrl::clean($settings['app_url'] ?? '');
        $retentionDays = (int)($settings['data_retention_days'] ?? 0);
        $violationRetentionDaysRaw = (int)($settings['violation_retention_days'] ?? 0);
        $violationRetentionDays = $violationRetentionDaysRaw > 0 ? $violationRetentionDaysRaw : $retentionDays;
        $reportableRetentionDays = RetentionService::windows()['reportable'];
        $appVersion = \ModerationHub\Version::CURRENT;
        $today      = date('d/m/Y');

        $totComments = DB::table('comments')->count();
        $totUsers    = DB::table('social_users')->count();
        $totBans     = DB::table('ban_records')->where('is_active', 1)->count();
        $totPages    = DB::table('connected_pages')->where('is_active', 1)->count();

        $vars = compact(
            'orgName','orgAddress','orgEmail','orgCountry','supervisory',
            'appUrl','retentionDays','violationRetentionDays','reportableRetentionDays','appVersion','today',
            'totComments','totUsers','totBans','totPages'
        );

        ob_start();
        extract($vars);
        require __DIR__ . '/../../public/dpia.php';
        $html = (string) ob_get_clean();

        $response->getBody()->write($html);
        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Disposition', 'inline; filename="dpia-' . date('Y-m-d') . '.html"')
            ->withStatus(200);
    }

    // ── GET /api/lia  ───────────────────────────────────────────────
    /**
     * Genera la LIA (Legitimate Interest Assessment / valutazione di
     * bilanciamento degli interessi) a supporto della base giuridica
     * dell'art. 6.1.f GDPR dichiarata al §4 della privacy policy.
     * Admin only. Restituisce HTML scaricabile come documento.
     */
    public function exportLia(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (!in_array($auth->role ?? '', ['admin', 'supervisor'], true)) {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        $settings = DB::table('app_settings')->pluck('value', 'key')->toArray();
        $orgName    = $settings['privacy_org_name']    ?? '[Titolare non configurato]';
        $orgAddress = $settings['privacy_org_address'] ?? '[Indirizzo non configurato]';
        $orgEmail   = $settings['privacy_org_email']   ?? '[Email non configurata]';
        $orgCountry = $settings['privacy_org_country'] ?? '[Paese non configurato]';
        $appUrl     = AppUrl::clean($settings['app_url'] ?? '');
        $appVersion = \ModerationHub\Version::CURRENT;
        $today      = date('d/m/Y');

        $recidivismLimit = (int) ($settings['recidivism_comment_ban_limit'] ?? 3);
        $banCfg          = $this->ban->getConfig();
        $retentionDays   = (int) ($settings['data_retention_days'] ?? 0);
        $violationRetentionDaysRaw = (int) ($settings['violation_retention_days'] ?? 0);
        $violationRetentionDays = $violationRetentionDaysRaw > 0 ? $violationRetentionDaysRaw : $retentionDays;
        $reportableRetentionDays = RetentionService::windows()['reportable'];

        $totComments = DB::table('comments')->count();
        $totUsers    = DB::table('social_users')->count();
        $totBans     = DB::table('ban_records')->where('is_active', 1)->count();

        $totAppeals    = DB::table('appeal_records')->count();
        $appealsAccept = DB::table('appeal_records')->where('status', 'accepted')->count();

        $vars = compact(
            'orgName', 'orgAddress', 'orgEmail', 'orgCountry',
            'appUrl', 'appVersion', 'today',
            'recidivismLimit', 'banCfg', 'retentionDays', 'violationRetentionDays', 'reportableRetentionDays',
            'totComments', 'totUsers', 'totBans',
            'totAppeals', 'appealsAccept',
        );

        ob_start();
        extract($vars);
        require __DIR__ . '/../../public/lia.php';
        $html = (string) ob_get_clean();

        $response->getBody()->write($html);
        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Disposition', 'inline; filename="lia-' . date('Y-m-d') . '.html"')
            ->withStatus(200);
    }

    // ── GET /api/retention/status  ───────────────────────────────────
    /**
     * Returns the configured retention window and the last cron execution.
     * Admin-only.
     */
    public function retentionStatus(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }

        $settings = DB::table('app_settings')
            ->whereIn('key', ['data_retention_days', 'violation_retention_days'])
            ->pluck('value', 'key');
        $days           = (int) ($settings['data_retention_days'] ?? 0);
        $violationDays  = (int) ($settings['violation_retention_days'] ?? 0);
        $effectiveViolationDays = $violationDays > 0 ? $violationDays : $days;
        $lastRun = (new RetentionService)->lastRun();

        return $this->json($response, [
            'retention_days'                => $days,
            'violation_retention_days'      => $violationDays,
            'effective_violation_retention_days' => $effectiveViolationDays,
            'effective_reportable_retention_days' => RetentionService::windows()['reportable'],
            'enabled'        => $days > 0 || $effectiveViolationDays > 0,
            'last_run'       => $lastRun,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────

    /** Vale per la sola prossima risposta: admin e supervisor vedono i nomi dei taggati. */
    private bool $showTaggedNames = false;

    /**
     * Negli elenchi di nascosti, approvati, segnalati e bannati admin e supervisor vedono il
     * nome dell'utente taggato; i moderatori il segnaposto. Ovunque altro (coda di revisione,
     * contesto della discussione, ricorsi) il segnaposto resta per tutti.
     */
    private function allowTagNames(ServerRequestInterface $request): void
    {
        $this->showTaggedNames = $this->isStaff($request->getAttribute('auth_user'));
    }

    private function json(Response $response, mixed $data, int $status = 200): ResponseInterface
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $show = $this->showTaggedNames;
        $this->showTaggedNames = false;
        $response->getBody()->write($this->maskTaggedNames($body, $show));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    /**
     * Campo con il testo di un commento → chiavi che ne contengono l'id nello stesso oggetto.
     * Per `content`, `previous_content` e `text` serve anche `received_at`, che distingue una
     * riga di commento da altri dati con lo stesso nome di campo.
     */
    private const TAG_TEXT_FIELDS = [
        'content'          => ['comment_id', 'id'],
        'previous_content' => ['comment_id', 'id'],
        'text'             => ['comment_id', 'id'],
        'comment_text'     => ['comment_id'],
        'trigger_comment'  => ['trigger_comment_id'],
    ];

    /**
     * I nomi degli utenti taggati nei testi dei commenti diventano «[UTENTE_TAGGATO_N]» in tutte
     * le risposte della dashboard; con $reveal restano, ma marcati perché si evidenzino. Il testo nel database non cambia; i documenti per le autorità
     * (HTML della segnalazione) non passano di qui e restano completi.
     */
    private function maskTaggedNames(string $json, bool $reveal = false): string
    {
        if (!preg_match('/"(?:content|previous_content|text|comment_text|trigger_comment)":/', $json)) {
            return $json;
        }
        try {
            $tree = json_decode($json);
            $ids  = [];
            $this->collectTagIds($tree, $ids);
            if ($ids === [] || !DB::schema()->hasColumn('comments', 'message_tags')) {
                return $json;
            }
            $map = [];
            foreach (DB::table('comments')->whereIn('id', array_keys($ids))->whereNotNull('message_tags')->pluck('message_tags', 'id') as $cid => $raw) {
                $map[(int) $cid] = TagMasker::decode($raw);
            }
            if ($map === [] || !$this->applyTagMask($tree, $map, $reveal)) {
                return $json;
            }
            return (string) json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        } catch (\Throwable) {
            return $json;   // senza maschera la dashboard funziona comunque
        }
    }

    /** @param array<int,true> $ids */
    private function collectTagIds(mixed $node, array &$ids): void
    {
        if (is_array($node)) {
            foreach ($node as $v) $this->collectTagIds($v, $ids);
            return;
        }
        if (!$node instanceof \stdClass) return;
        foreach (self::TAG_TEXT_FIELDS as $field => $idKeys) {
            $id = $this->tagCommentId($node, $field, $idKeys);
            if ($id !== null) $ids[$id] = true;
        }
        foreach (get_object_vars($node) as $v) {
            if (is_array($v) || is_object($v)) $this->collectTagIds($v, $ids);
        }
    }

    /** @param array<int,list<array{id:string,name:string,offset:int,length:int}>> $map */
    private function applyTagMask(mixed $node, array $map, bool $reveal): bool
    {
        $changed = false;
        if (is_array($node)) {
            foreach ($node as $v) $changed = $this->applyTagMask($v, $map, $reveal) || $changed;
            return $changed;
        }
        if (!$node instanceof \stdClass) return false;
        foreach (self::TAG_TEXT_FIELDS as $field => $idKeys) {
            $id = $this->tagCommentId($node, $field, $idKeys);
            if ($id === null || !isset($map[$id])) continue;
            $masked = TagMasker::mask((string) $node->$field, $map[$id], $reveal);
            if ($masked !== $node->$field) {
                $node->$field = $masked;
                $changed = true;
            }
        }
        foreach (get_object_vars($node) as $v) {
            if (is_array($v) || is_object($v)) $changed = $this->applyTagMask($v, $map, $reveal) || $changed;
        }
        return $changed;
    }

    /** @param list<string> $idKeys */
    private function tagCommentId(\stdClass $node, string $field, array $idKeys): ?int
    {
        if (!isset($node->$field) || !is_string($node->$field) || $node->$field === '') return null;
        if (in_array($field, ['content', 'previous_content', 'text'], true) && !property_exists($node, 'received_at')) return null;
        foreach ($idKeys as $k) {
            if (isset($node->$k) && is_numeric($node->$k)) return (int) $node->$k;
        }
        return null;
    }

    /**
     * Atomically update a single key in the .env file and propagate to $_ENV/putenv.
     * Creates the key at the end of the file if not already present.
     */
    private function writeEnvKey(string $key, string $value): void
    {
        $envFile = dirname(__DIR__, 2) . '/.env';
        if (!is_file($envFile) || !is_writable($envFile)) {
            throw new \RuntimeException('.env non trovato o non scrivibile.');
        }

        $content = file_get_contents($envFile);
        if ($content === false) {
            // Mai riscrivere il .env partendo da un contenuto non letto: lo si troncherebbe
            throw new \RuntimeException('.env non leggibile.');
        }
        $quoted  = '"' . addcslashes($value, '"\\') . '"';
        $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
        $line    = $key . '=' . $quoted;

        if (preg_match($pattern, $content)) {
            // Callback: il valore non viene interpretato come riferimento ($1, \1) da preg_replace
            $content = (string) preg_replace_callback($pattern, fn() => $line, $content);
        } else {
            $content .= "\n" . $line . "\n";
        }

        $tmp = $envFile . '.tmp.' . getmypid();
        if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $envFile)) {
            @unlink($tmp);
            throw new \RuntimeException('.env non scrivibile.');
        }

        $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }
}