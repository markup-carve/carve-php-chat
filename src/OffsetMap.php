<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

/**
 * Converts many offsets into one text between bytes and the offset unit of a flavor, in one pass over the text.
 *
 * @internal
 */
final class OffsetMap
{
    /**
     * @param string $text
     * @param array<int> $bytes Byte offsets, in any order.
     * @param \MarkupCarve\Chat\OffsetUnit $unit
     *
     * @return array<int, int> Each byte offset with its offset in the unit.
     */
    public static function fromBytes(string $text, array $bytes, OffsetUnit $unit): array
    {
        sort($bytes);
        $map = [];
        $from = $units = 0;
        foreach ($bytes as $byte) {
            $units += self::count(substr($text, $from, $byte - $from), $unit);
            $map[$byte] = $units;
            $from = $byte;
        }

        return $map;
    }

    /**
     * @param string $text
     * @param array<int> $offsets Offsets in the unit, in any order.
     * @param \MarkupCarve\Chat\OffsetUnit $unit
     *
     * @return array<int, int> Each offset with its byte offset.
     */
    public static function toBytes(string $text, array $offsets, OffsetUnit $unit): array
    {
        if ($offsets === [] || $unit === OffsetUnit::Utf8) {
            return array_combine($offsets, $offsets);
        }
        [$encoding, $width] = $unit === OffsetUnit::Utf16 ? ['UTF-16LE', 2] : ['UTF-32LE', 4];
        $encoded = (string)mb_convert_encoding($text, $encoding, 'UTF-8');
        sort($offsets);
        $map = [];
        $from = $bytes = 0;
        foreach ($offsets as $offset) {
            $part = substr($encoded, $from * $width, ($offset - $from) * $width);
            $bytes += strlen((string)mb_convert_encoding($part, 'UTF-8', $encoding));
            $map[$offset] = $bytes;
            $from = $offset;
        }

        return $map;
    }

    /**
     * Telegram documents its entity offsets in UTF-16 code units, so a character outside the BMP counts as two.
     * Measuring in the wrong unit shifts every range that follows such a character.
     */
    private static function count(string $text, OffsetUnit $unit): int
    {
        return match ($unit) {
            OffsetUnit::Utf8 => strlen($text),
            OffsetUnit::Codepoints => mb_strlen($text, 'UTF-8'),
            OffsetUnit::Utf16 => intdiv(strlen((string)mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2),
        };
    }
}
