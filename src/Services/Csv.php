<?php
// src/Services/Csv.php
declare(strict_types=1);

namespace ModerationHub\Services;

/**
 * Righe CSV al riparo dall'iniezione di formule nei fogli di calcolo. Tutti i campi sono
 * sempre tra virgolette. Le virgolette però non bastano se il file viene aperto con il
 * separatore sbagliato (`;` al posto di `,` o viceversa): il testo si spezza in più celle,
 * quindi l'apostrofo va messo anche all'interno del valore, dove può nascere una cella.
 */
final class Csv
{
    /** Caratteri che fanno partire una formula, comprese le varianti a larghezza intera. */
    private const FORMULA = '(?:=|\+|-|@|＝|＋|－|＠)';

    /**
     * @param array<mixed> $values
     * @param ','|';' $delimiter
     */
    public static function line(array $values, string $delimiter): string
    {
        $cells = array_map(
            static fn($v) => '"' . str_replace('"', '""', self::safe($v, $delimiter)) . '"',
            array_values($values),
        );
        return implode($delimiter, $cells) . "\n";
    }

    /** @param ','|';' $delimiter separatore del file */
    public static function safe(mixed $v, string $delimiter): string
    {
        $s = str_replace("\0", '', (string) $v);

        // Dentro il valore: dopo l'altro separatore, una tabulazione o un a capo
        $other = $delimiter === ',' ? ';' : ',';
        $s = (string) preg_replace('/[' . $other . '\t\r\n](?=[ \t"]*' . self::FORMULA . ')/', "$0'", $s);

        // All'inizio della cella
        return preg_match('/^(?:[\t\r\n]| *' . self::FORMULA . ')/', $s) ? "'" . $s : $s;
    }
}
