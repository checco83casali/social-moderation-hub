<?php
// src/Services/ApiUsageService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Illuminate\Database\Capsule\Manager as DB;
use Monolog\Logger;

/**
 * Registro dei consumi dell'API Anthropic e stima dei costi.
 *
 * I token sono quelli restituiti dall'API nel campo `usage`; il costo è una stima fatta con
 * il listino qui sotto (sconti, crediti e imposte esclusi), calcolata al momento della
 * chiamata: un cambio di listino non altera lo storico. Le chiamate senza risposta
 * (timeout, errori) non hanno `usage` e non vengono contate.
 */
class ApiUsageService
{
    /**
     * USD per milione di token [input, output], per prefisso dell'ID modello.
     * Listino: https://platform.claude.com/docs/en/about-claude/pricing
     * Aggiornare qui quando si cambia modello in ClaudeService.
     */
    private const PRICES = [
        'claude-haiku-4-5'  => [1.0, 5.0],
        'claude-sonnet-4-6' => [3.0, 15.0],
        'claude-haiku-5-5'  => [0.1, 0.5],   // prompt fino a 100.000 token
        'claude-sonnet-5-5' => [2.0, 10.0],
    ];

    /** Moltiplicatori sul prezzo input per la cache (durata 5 minuti). */
    private const CACHE_WRITE_FACTOR = 1.25;
    private const CACHE_WRITE_1H_FACTOR = 2.0;
    private const CACHE_READ_FACTOR  = 0.10;

    /** Ricerca web: 10 USD ogni 1.000 ricerche. */
    private const WEB_SEARCH_USD = 0.01;

    /** Chiamate che compongono la moderazione; `moderation_fast` avviene una volta per valutazione. */
    private const MODERATION_TYPES = ['moderation_fast', 'moderation_deep'];

    private const LABELS = [
        'moderation_fast'     => 'Moderazione (Haiku)',
        'moderation_deep'     => 'Moderazione approfondita (Sonnet)',
        'fact_check'          => 'Fact-check: bozza',
        'fact_check_sources'  => 'Fact-check: ricerca fonti',
        'fact_check_verify'   => 'Fact-check: verifica fonti',
        'whataboutism'        => 'Whataboutism: bozza',
        'whataboutism_verify' => 'Whataboutism: verifica',
        'post_context'        => 'Contesto del post',
        'ai_training'         => 'Training AI',
    ];

    public function __construct(private readonly ?Logger $logger = null) {}

    /**
     * Costo stimato in USD di una risposta, null se il modello non è nel listino.
     *
     * @param array<string,mixed> $usage Campo `usage` della risposta API
     */
    public static function estimateCost(string $model, array $usage): ?float
    {
        foreach (self::PRICES as $prefix => [$inputPrice, $outputPrice]) {
            if (!str_starts_with($model, $prefix)) continue;

            $t = self::tokens($usage);
            // Le scritture con durata di 1 ora costano il doppio (l'API le riporta a parte)
            $write1h    = min($t['cache_write_tokens'], (int) ($usage['cache_creation']['ephemeral_1h_input_tokens'] ?? 0));
            $inputUnits = $t['input_tokens']
                + ($t['cache_write_tokens'] - $write1h) * self::CACHE_WRITE_FACTOR
                + $write1h * self::CACHE_WRITE_1H_FACTOR
                + $t['cache_read_tokens']  * self::CACHE_READ_FACTOR;

            return ($inputUnits * $inputPrice + $t['output_tokens'] * $outputPrice) / 1_000_000
                + $t['web_searches'] * self::WEB_SEARCH_USD;
        }
        return null;
    }

    /**
     * Salva i consumi di una risposta. Non lancia mai: la contabilità non deve fermare
     * la moderazione (per esempio se la migrazione 015 non è ancora applicata).
     *
     * @param mixed $body Risposta API decodificata
     */
    public function record(string $callType, string $model, mixed $body): void
    {
        if (!is_array($body) || !is_array($body['usage'] ?? null)) return;

        try {
            $cost = self::estimateCost($model, $body['usage']);
            DB::table('api_usage')->insert(self::tokens($body['usage']) + [
                'call_type'  => $callType,
                'model'      => $model,
                'cost_usd'   => $cost === null ? null : round($cost, 6),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->logger?->warning('[ApiUsage] record failed: ' . $e->getMessage());
        }
    }

    /**
     * Riepilogo degli ultimi $days giorni.
     *
     * @return array{period_days:int,total_usd:float,evaluations:int,moderation_usd:float,
     *               moderation_avg_usd:float|null,unpriced_calls:int,prompt_tokens_avg:int|null,
     *               totals:array<string,int|float>,by_type:list<array<string,mixed>>}
     */
    public function summary(int $days = 30): array
    {
        $rows = DB::table('api_usage')
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - $days * 86400))
            ->selectRaw('call_type, COUNT(*) AS calls, SUM(input_tokens) AS input_tokens,
                         SUM(output_tokens) AS output_tokens, SUM(web_searches) AS web_searches,
                         SUM(cache_write_tokens) AS cache_write_tokens, SUM(cache_read_tokens) AS cache_read_tokens,
                         SUM(cost_usd) AS cost_usd,
                         SUM(CASE WHEN cost_usd IS NULL THEN 1 ELSE 0 END) AS unpriced')
            ->groupBy('call_type')
            ->get();

        $total = 0.0;
        $moderation = 0.0;
        $evaluations = 0;
        $unpriced = 0;
        $unpricedModeration = 0;
        $byType = [];
        $totals = ['calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cache_write_tokens' => 0, 'cache_read_tokens' => 0];
        $promptTokensAvg = null;
        foreach ($rows as $r) {
            $cost = (float) $r->cost_usd;
            $total    += $cost;
            $unpriced += (int) $r->unpriced;
            if (in_array($r->call_type, self::MODERATION_TYPES, true)) {
                $moderation         += $cost;
                $unpricedModeration += (int) $r->unpriced;
            }
            if ($r->call_type === 'moderation_fast') {
                $evaluations = (int) $r->calls;
                // Dimensione reale del prompt: ciò che è stato letto, scritto in cache o inviato normalmente
                $promptTokensAvg = $evaluations > 0
                    ? (int) round(((int) $r->input_tokens + (int) $r->cache_write_tokens + (int) $r->cache_read_tokens) / $evaluations)
                    : null;
            }
            $totals['calls']              += (int) $r->calls;
            $totals['input_tokens']       += (int) $r->input_tokens;
            $totals['output_tokens']      += (int) $r->output_tokens;
            $totals['cache_write_tokens'] += (int) $r->cache_write_tokens;
            $totals['cache_read_tokens']  += (int) $r->cache_read_tokens;
            $byType[] = [
                'type'          => $r->call_type,
                'label'         => self::LABELS[$r->call_type] ?? $r->call_type,
                'calls'         => (int) $r->calls,
                'input_tokens'  => (int) $r->input_tokens,
                'output_tokens' => (int) $r->output_tokens,
                'cache_write_tokens' => (int) $r->cache_write_tokens,
                'cache_read_tokens'  => (int) $r->cache_read_tokens,
                'web_searches'  => (int) $r->web_searches,
                'cost_usd'      => round($cost, 6),
            ];
        }
        usort($byType, fn(array $a, array $b) => $b['cost_usd'] <=> $a['cost_usd']);

        return [
            'period_days'        => $days,
            'total_usd'          => round($total, 6),
            'evaluations'        => $evaluations,
            'moderation_usd'     => round($moderation, 6),
            // Con chiamate senza prezzo la media risulterebbe più bassa del vero: non si calcola
            'moderation_avg_usd' => ($evaluations > 0 && $unpricedModeration === 0)
                ? round($moderation / $evaluations, 6)
                : null,
            'unpriced_calls'     => $unpriced,
            'prompt_tokens_avg'  => $promptTokensAvg,
            'totals'             => $totals + ['cost_usd' => round($total, 6)],
            'by_type'            => $byType,
        ];
    }

    /**
     * L'unico dato esposto sulla pagina pubblica: costo medio della moderazione per commento
     * valutato. Null se l'amministratore non ha attivato l'opzione o non ci sono dati.
     *
     * @return array{average_per_comment_usd:float,period_days:int}|null
     */
    public function publicEstimate(): ?array
    {
        try {
            $enabled = DB::table('app_settings')->where('key', 'public_cost_enabled')->value('value');
            if ((string) $enabled !== '1') return null;

            $s = $this->summary(30);
            return $s['moderation_avg_usd'] === null ? null : [
                'average_per_comment_usd' => $s['moderation_avg_usd'],
                'period_days'             => $s['period_days'],
            ];
        } catch (\Throwable $e) {
            error_log('[api cost] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param array<string,mixed> $usage
     * @return array{input_tokens:int,output_tokens:int,cache_write_tokens:int,cache_read_tokens:int,web_searches:int}
     */
    private static function tokens(array $usage): array
    {
        return [
            'input_tokens'       => (int) ($usage['input_tokens'] ?? 0),
            'output_tokens'      => (int) ($usage['output_tokens'] ?? 0),
            'cache_write_tokens' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
            'cache_read_tokens'  => (int) ($usage['cache_read_input_tokens'] ?? 0),
            'web_searches'       => (int) ($usage['server_tool_use']['web_search_requests'] ?? 0),
        ];
    }
}
