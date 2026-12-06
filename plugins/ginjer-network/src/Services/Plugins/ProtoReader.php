<?php

namespace Ginjer\Network\Services\Plugins;

/**
 * A reader for protobuf's wire format, just enough for spark's profile files. It walks a message
 * by offsets, so nested messages aren't copied out of a big file.
 *
 * Wire types: 0 varint, 1 64-bit, 2 length-delimited, 5 32-bit. A field that doesn't fit stops the
 * walk instead of reading garbage.
 */
final class ProtoReader
{
    /**
     * @return \Generator<int, array{0: int, 1: int, 2: int|float|string}> [field number, wire type, value]; length-delimited
     *         fields yield [start offset, length] packed as "start:length" in a string
     */
    public static function fields(string $b, int $start = 0, ?int $end = null): \Generator
    {
        $pos = $start;
        $end ??= strlen($b);
        while ($pos < $end) {
            $key = self::varint($b, $pos, $end);
            if ($key === null) {
                return;
            }
            $field = $key >> 3;
            $wire = $key & 7;
            switch ($wire) {
                case 0:
                    $value = self::varint($b, $pos, $end);
                    if ($value === null) {
                        return;
                    }
                    yield [$field, 0, $value];
                    break;
                case 1:
                    if ($pos + 8 > $end) {
                        return;
                    }
                    yield [$field, 1, unpack('e', substr($b, $pos, 8))[1]];
                    $pos += 8;
                    break;
                case 2:
                    $length = self::varint($b, $pos, $end);
                    if ($length === null || $length < 0 || $pos + $length > $end) {
                        return;
                    }
                    yield [$field, 2, $pos . ':' . $length];
                    $pos += $length;
                    break;
                case 5:
                    if ($pos + 4 > $end) {
                        return;
                    }
                    yield [$field, 5, unpack('V', substr($b, $pos, 4))[1]];
                    $pos += 4;
                    break;
                default:
                    return; // groups and anything unknown: stop
            }
        }
    }

    /** @return array{0: int, 1: int} start and length of a length-delimited value from fields() */
    public static function span(string|int|float $value): array
    {
        [$start, $length] = explode(':', (string) $value);

        return [(int) $start, (int) $length];
    }

    public static function string(string $b, string|int|float $value): string
    {
        [$start, $length] = self::span($value);

        return substr($b, $start, $length);
    }

    /**
     * A repeated numeric field, packed (one length-delimited value) or not (one entry per field),
     * since parsers must accept both.
     *
     * @param  'double'|'varint'  $type
     * @return list<int|float>
     */
    public static function repeated(string $b, int $wire, string|int|float $value, string $type): array
    {
        if ($wire === 2) {
            [$start, $length] = self::span($value);
            $out = [];
            if ($type === 'double') {
                for ($i = 0; $i + 8 <= $length; $i += 8) {
                    $out[] = unpack('e', substr($b, $start + $i, 8))[1];
                }
            } else {
                $pos = $start;
                $end = $start + $length;
                while ($pos < $end && ($v = self::varint($b, $pos, $end)) !== null) {
                    $out[] = $v;
                }
            }

            return $out;
        }

        return [$value];
    }

    /** A map<string, string> entry (key = 1, value = 2). @return array{0: string, 1: string} */
    public static function mapEntry(string $b, string $value): array
    {
        [$start, $length] = self::span($value);
        $key = '';
        $val = '';
        foreach (self::fields($b, $start, $start + $length) as [$field, $wire, $v]) {
            if ($wire === 2 && $field === 1) {
                $key = self::string($b, $v);
            } elseif ($wire === 2 && $field === 2) {
                $val = self::string($b, $v);
            }
        }

        return [$key, $val];
    }

    private static function varint(string $b, int &$pos, int $end): ?int
    {
        $result = 0;
        $shift = 0;
        while ($pos < $end) {
            $byte = ord($b[$pos++]);
            $result |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
            if ($shift > 63) {
                return null;
            }
        }

        return null;
    }
}
