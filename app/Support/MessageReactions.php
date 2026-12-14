<?php

namespace App\Support;

use App\Models\MessageReaction;
use Illuminate\Support\Collection;

/**
 * Catálogo de reacciones y cálculo agregado sin N+1.
 *
 * Los seis emojis rápidos se conservan como atajo de UI y para fijar el orden
 * de salida, pero el servidor acepta cualquier emoji válido. La comparación es
 * por igualdad exacta de la cadena: ❤️ (con U+FE0F) y ❤ (sin selector) son
 * reacciones distintas.
 */
final class MessageReactions
{
    /** Emojis rápidos: se listan primero y en este orden. */
    public const EMOJIS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    /** Tope de bytes UTF-8 que acepta la validación. */
    public const MAX_BYTES = 32;

    /** Tope de puntos de código (grafemas aproximados) que acepta la validación. */
    public const MAX_CODE_POINTS = 8;

    /**
     * Rangos de puntos de código que cuentan como símbolo/emoji base.
     * Incluye los bloques Unicode habituales de símbolos y emojis, además de
     * los indicadores regionales (banderas) y los modificadores de tono.
     */
    private const BASE_RANGES = [
        [0x00A9, 0x00A9], // ©
        [0x00AE, 0x00AE], // ®
        [0x203C, 0x203C],
        [0x2049, 0x2049],
        [0x2122, 0x2122], // ™
        [0x2139, 0x2139],
        [0x2190, 0x21FF], // flechas
        [0x2300, 0x23FF], // símbolos técnicos (⌚, ⏰, ⏳…)
        [0x2460, 0x24FF], // números y letras encerrados
        [0x2600, 0x27BF], // símbolos misceláneos y dingbats
        [0x2900, 0x297F], // flechas suplementarias
        [0x2B00, 0x2BFF], // símbolos y flechas misceláneos
        [0x3030, 0x3030],
        [0x303D, 0x303D],
        [0x3297, 0x3297],
        [0x3299, 0x3299],
        [0x1F000, 0x1FAFF], // emojis: caras, gestos, transporte, animales, objetos…
        [0x1F1E6, 0x1F1FF], // indicadores regionales (banderas)
        [0x1F3FB, 0x1F3FF], // tonos de piel
    ];

    /**
     * Caracteres que sólo tienen sentido acompañando a un emoji base:
     * selectores de variación, ZWJ, keycap y etiquetas de subdivisiones.
     */
    private const JOINER_RANGES = [
        [0x200D, 0x200D], // ZWJ
        [0x20E3, 0x20E3], // enclosing keycap
        [0xFE00, 0xFE0F], // selectores de variación (incluye U+FE0F)
        [0xE0020, 0xE007F], // tags de banderas/subdivisiones
    ];

    /**
     * Devuelve el resumen por mensaje consultando las reacciones de toda la
     * página en una sola consulta.
     *
     * @param  array<int, int|string>  $messageIds
     * @return array<int, array<int, array{emoji: string, count: int, reacted_by_me: bool}>>
     */
    public static function summariesFor(array $messageIds, int $viewerId): array
    {
        $ids = array_values(array_unique(array_map('intval', $messageIds)));
        if ($ids === []) {
            return [];
        }

        $rows = MessageReaction::query()
            ->whereIn('message_id', $ids)
            ->get(['message_id', 'emoji', 'user_id'])
            ->groupBy('message_id');

        $summaries = [];
        foreach ($ids as $id) {
            $summaries[$id] = self::summarize($rows->get($id, collect()), $viewerId);
        }

        return $summaries;
    }

    /**
     * @param  Collection<int, MessageReaction>  $rows
     * @return array<int, array{emoji: string, count: int, reacted_by_me: bool}>
     */
    public static function summarize(Collection $rows, int $viewerId): array
    {
        $counts = [];
        $mine = [];
        foreach ($rows as $row) {
            $emoji = (string) $row->emoji;
            if ($emoji === '') {
                continue;
            }
            $counts[$emoji] = ($counts[$emoji] ?? 0) + 1;
            if ((int) $row->user_id === $viewerId) {
                $mine[$emoji] = true;
            }
        }

        $summary = [];
        foreach (self::orderedEmojis($counts) as $emoji) {
            $summary[] = [
                'emoji' => $emoji,
                'count' => $counts[$emoji],
                'reacted_by_me' => isset($mine[$emoji]),
            ];
        }

        return $summary;
    }

    /**
     * Agregado neutro para el evento de broadcasting: sin datos del visor.
     *
     * @param  Collection<int, MessageReaction>  $rows
     * @return array<int, array{emoji: string, count: int}>
     */
    public static function counts(Collection $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $emoji = (string) $row->emoji;
            if ($emoji === '') {
                continue;
            }
            $counts[$emoji] = ($counts[$emoji] ?? 0) + 1;
        }

        $result = [];
        foreach (self::orderedEmojis($counts) as $emoji) {
            $result[] = ['emoji' => $emoji, 'count' => $counts[$emoji]];
        }

        return $result;
    }

    /**
     * Valida una reacción libre sin depender del set fijo.
     *
     * Reglas (spec 007): cadena UTF-8 de 1 a 32 bytes, entre 1 y 8 puntos de
     * código, al menos un punto de código en rangos de símbolo/emoji y ningún
     * carácter ajeno (letras, dígitos, espacios, `<`, `>` o controles).
     * Se admiten selectores de variación, ZWJ, tonos de piel y secuencias
     * keycap (`1️⃣`, `#️⃣`). Sólo se guarda la cadena recibida; no se normaliza.
     */
    public static function isValidEmoji(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        // Tope en bytes, no en caracteres: protege el tamaño real del payload.
        if (strlen($value) > self::MAX_BYTES) {
            return false;
        }
        // preg_match con /u falla ante bytes que no forman UTF-8 válido.
        if (preg_match('//u', $value) !== 1) {
            return false;
        }

        $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $total = count($characters);
        if ($total < 1 || $total > self::MAX_CODE_POINTS) {
            return false;
        }

        $hasBase = false;
        foreach ($characters as $index => $character) {
            $codePoint = mb_ord($character, 'UTF-8');
            if ($codePoint === false) {
                return false;
            }

            // Secuencias keycap: el carácter ASCII (#, *, 0-9) es válido sólo
            // si forma parte de keycap (seguido de U+FE0F opcional y U+20E3).
            if ($codePoint < 0x80 && self::isKeycapBase($characters, $index)) {
                $hasBase = true;

                continue;
            }
            // Todo ASCII suelto queda fuera: letras, dígitos, espacios, `<`, `>`, controles.
            if ($codePoint < 0x80) {
                return false;
            }
            if (self::inRanges($codePoint, self::BASE_RANGES)) {
                $hasBase = true;

                continue;
            }
            if (self::inRanges($codePoint, self::JOINER_RANGES)) {
                continue;
            }

            return false;
        }

        return $hasBase;
    }

    /**
     * Orden estable: primero los seis rápidos en su orden y después el resto
     * por número de reacciones descendente y, en empate, por punto de código.
     *
     * @param  array<string, int>  $counts
     * @return array<int, string>
     */
    public static function orderedEmojis(array $counts): array
    {
        $ordered = [];
        foreach (self::EMOJIS as $emoji) {
            if (($counts[$emoji] ?? 0) > 0) {
                $ordered[] = $emoji;
            }
        }

        $rest = [];
        foreach ($counts as $emoji => $count) {
            $emoji = (string) $emoji;
            if ($count > 0 && !in_array($emoji, self::EMOJIS, true)) {
                $rest[] = $emoji;
            }
        }

        usort($rest, static function (string $left, string $right) use ($counts): int {
            $byCount = ($counts[$right] ?? 0) <=> ($counts[$left] ?? 0);

            return $byCount !== 0
                ? $byCount
                : self::firstCodePoint($left) <=> self::firstCodePoint($right);
        });

        return array_merge($ordered, $rest);
    }

    /**
     * @param  array<int, string>  $characters
     */
    private static function isKeycapBase(array $characters, int $index): bool
    {
        $next = $characters[$index + 1] ?? null;
        if ($next === null) {
            return false;
        }
        if (mb_ord($next, 'UTF-8') === 0x20E3) {
            return true;
        }

        $afterNext = $characters[$index + 2] ?? null;

        return $afterNext !== null
            && mb_ord($next, 'UTF-8') === 0xFE0F
            && mb_ord($afterNext, 'UTF-8') === 0x20E3;
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $ranges
     */
    private static function inRanges(int $codePoint, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($codePoint >= $start && $codePoint <= $end) {
                return true;
            }
        }

        return false;
    }

    private static function firstCodePoint(string $emoji): int
    {
        return (int) mb_ord(mb_substr($emoji, 0, 1, 'UTF-8'), 'UTF-8');
    }
}
