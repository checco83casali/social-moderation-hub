<?php
// src/Services/TagMasker.php
declare(strict_types=1);

namespace ModerationHub\Services;

/**
 * Sostituisce i nomi degli utenti taggati in un commento con un segnaposto neutro
 * («[UTENTE_TAGGATO_1]»), così alla pipeline AI e alla dashboard non arrivano i nomi di terzi
 * che non c'entrano con la moderazione. Il testo del commento nel database resta quello originale.
 *
 * Solo i tag di tipo `user` (profili personali): le pagine e i personaggi pubblici taggati come
 * pagina restano col nome, perché servono a giudicare una critica. La stessa persona, taggata
 * più volte, ha sempre lo stesso numero.
 *
 * Funzioni pure, senza database né rete.
 */
final class TagMasker
{
    public const PLACEHOLDER = 'UTENTE_TAGGATO';

    /** Separatore invisibile (U+2063) attorno ai nomi dei taggati lasciati in chiaro. */
    public const MARK = "\u{2063}";

    /** Riconosce i segnaposto nel testo già prodotto (per evidenziarli in dashboard). */
    public const PLACEHOLDER_PATTERN = '/\[' . self::PLACEHOLDER . '_\d+\]/';

    /**
     * Riduce `message_tags` di Facebook ai soli tag utente con tutti i dati necessari.
     * Accetta sia l'elenco dei commenti sia la mappa per posizione dei post.
     *
     * @return list<array{id:string,name:string,offset:int,length:int}>
     */
    public static function normalize(mixed $raw): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $tag) {
            if (!is_array($tag)) {
                continue;
            }
            // I post danno una mappa posizione → elenco di tag
            if (isset($tag[0]) && is_array($tag[0])) {
                foreach (self::normalize($tag) as $t) $out[] = $t;
                continue;
            }
            $name = trim((string) ($tag['name'] ?? ''));
            $id   = (string) ($tag['id'] ?? '');
            if ($name === '' || $id === '' || ($tag['type'] ?? 'user') !== 'user') {
                continue;
            }
            $out[] = [
                'id'     => $id,
                'name'   => $name,
                'offset' => max(0, (int) ($tag['offset'] ?? 0)),
                'length' => (int) ($tag['length'] ?? mb_strlen($name)),
            ];
        }
        return $out;
    }

    /**
     * JSON da salvare nella colonna comments.message_tags (null = nessun tag utente).
     *
     * @param array<int,mixed> $tags
     */
    public static function encode(array $tags): ?string
    {
        $tags = self::normalize($tags);
        return $tags === [] ? null : (string) json_encode($tags, JSON_UNESCAPED_UNICODE);
    }

    /** @return list<array{id:string,name:string,offset:int,length:int}> */
    public static function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') return [];
        $data = json_decode($json, true);
        return self::normalize(is_array($data) ? $data : []);
    }

    /**
     * Il testo con i nomi dei tag utente sostituiti dai segnaposto.
     * Se la posizione indicata da Facebook non corrisponde al nome (per esempio per le emoji,
     * che spostano il conteggio dei caratteri) si cerca il nome nel testo. Anche le altre
     * volte in cui lo stesso nome compare senza tag vengono sostituite.
     *
     * Con $reveal i nomi restano, ma racchiusi tra due «separatori invisibili» (U+2063): la
     * dashboard li evidenzia come tag per chi può vedere il nome.
     *
     * @param array<int,mixed>|null $tags tag normalizzati o grezzi di Facebook
     */
    public static function mask(string $text, ?array $tags, bool $reveal = false): string
    {
        $tags = self::normalize($tags ?? []);
        if ($text === '' || $tags === []) return $text;

        usort($tags, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

        // Numero progressivo per persona (stesso id = stesso numero)
        $numbers = [];
        foreach ($tags as $t) {
            if (!isset($numbers[$t['id']])) $numbers[$t['id']] = count($numbers) + 1;
        }

        // Intervalli da sostituire: [inizio, lunghezza, numero], in caratteri
        $total = mb_strlen($text);
        $spans = [];
        $taken = [];
        foreach ($tags as $t) {
            $nameLen = mb_strlen($t['name']);
            $start   = null;
            if ($t['offset'] + $nameLen <= $total && mb_substr($text, $t['offset'], $nameLen) === $t['name']) {
                $start = $t['offset'];
            } else {
                $from = 0;
                while (($pos = mb_strpos($text, $t['name'], $from)) !== false) {
                    if (!self::overlaps($taken, $pos, $nameLen)) { $start = $pos; break; }
                    $from = $pos + 1;
                }
            }
            if ($start === null || self::overlaps($taken, $start, $nameLen)) continue;
            $taken[] = [$start, $nameLen];
            $spans[] = [$start, $nameLen, $numbers[$t['id']]];
        }
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $out = '';
        $cur = 0;
        foreach ($spans as [$start, $len, $n]) {
            $out .= mb_substr($text, $cur, $start - $cur) . self::label($n);
            $cur  = $start + $len;
        }
        $out .= mb_substr($text, $cur);

        // Lo stesso nome completo scritto altrove senza tag (più lunghi per primi). Solo nomi di più
        // parole: un nome singolo come «Anna» cambierebbe anche «Annabella».
        $pairs = [];
        foreach ($tags as $t) {
            if (str_contains($t['name'], ' ')) $pairs[$t['name']] = [$t['name'], $numbers[$t['id']]];
        }
        $pairs = array_values($pairs);
        usort($pairs, static fn(array $a, array $b): int => mb_strlen($b[0]) <=> mb_strlen($a[0]));
        foreach ($pairs as [$name, $n]) {
            $out = str_replace($name, self::label($n), $out);
        }

        if ($reveal) {
            $nameOf = [];
            foreach ($tags as $t) $nameOf[$numbers[$t['id']]] = $t['name'];
            foreach ($nameOf as $n => $name) {
                $out = str_replace(self::label($n), self::MARK . $name . self::MARK, $out);
            }
        }
        return $out;
    }

    public static function label(int $n): string
    {
        return '[' . self::PLACEHOLDER . '_' . $n . ']';
    }

    /** @param list<array{0:int,1:int}> $taken */
    private static function overlaps(array $taken, int $start, int $len): bool
    {
        foreach ($taken as [$s, $l]) {
            if ($start < $s + $l && $s < $start + $len) return true;
        }
        return false;
    }
}
