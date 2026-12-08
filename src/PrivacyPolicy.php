<?php
// src/PrivacyPolicy.php
declare(strict_types=1);

namespace ModerationHub;

/**
 * Versione e data del testo dell'informativa (public/privacy.php). Vivono nel codice perché
 * il testo arriva con gli aggiornamenti: ogni installazione aggiornata mostra la data nuova
 * senza toccare le Impostazioni. A ogni modifica del testo vanno aggiornate entrambe.
 */
final class PrivacyPolicy
{
    public const VERSION = '1.5';
    public const REVISED = '2026-12-08';

    private const MONTHS_IT = [
        'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno',
        'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre',
    ];
    private const MONTHS_EN = [
        'january', 'february', 'march', 'april', 'may', 'june',
        'july', 'august', 'september', 'october', 'november', 'december',
    ];

    /**
     * La data impostata dall'operatore ("GG mese AAAA / DD Month YYYY") vale solo se successiva
     * a quella del testo, per esempio dopo una sua modifica ai dati del Titolare.
     *
     * @return array{it: string, en: string}
     */
    public static function dates(string $operatorDate = ''): array
    {
        $parts = array_map('trim', explode('/', $operatorDate, 2));
        $it = $parts[0];
        $en = $parts[1] ?? $it;

        $time = strtotime(str_ireplace(self::MONTHS_IT, self::MONTHS_EN, $en));
        if ($time !== false && $time > (int) strtotime(self::REVISED)) {
            return ['it' => $it, 'en' => $en];
        }

        $revised = (int) strtotime(self::REVISED);
        return [
            'it' => date('d', $revised) . ' ' . ucfirst(self::MONTHS_IT[(int) date('n', $revised) - 1]) . ' ' . date('Y', $revised),
            'en' => date('d F Y', $revised),
        ];
    }
}
