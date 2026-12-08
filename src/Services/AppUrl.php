<?php
// src/Services/AppUrl.php
declare(strict_types=1);

namespace ModerationHub\Services;

/**
 * URL pubblico dell'installazione (app_url): finisce in link e fogli di stile di pagine
 * pubbliche e documenti, quindi si accettano solo indirizzi http/https ben formati.
 * Si usa sia al salvataggio sia in lettura (per i valori salvati in precedenza).
 */
final class AppUrl
{
    private const PATTERN = '~^https?://'
        . '(?:\[[0-9a-f:.]+\]|[\p{L}\p{N}][\p{L}\p{M}\p{N}_.-]*)'   // host o IPv6
        . '(?::(\d{1,5}))?'                                          // porta
        . '(?:/[^\s\p{C}"\'<>\\\\^`{}|?#]*)?$~iuD';                  // percorso, senza query né frammento

    /** L'URL senza barra finale, oppure stringa vuota se non è valido. */
    public static function clean(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $url = rtrim(trim($value), '/');
        if (strlen($url) > 512 || preg_match(self::PATTERN, $url, $m) !== 1) {
            return '';
        }
        return (int) ($m[1] ?? 0) <= 65535 ? $url : '';
    }
}
