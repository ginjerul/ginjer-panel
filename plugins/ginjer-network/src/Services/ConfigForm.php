<?php

namespace Ginjer\Network\Services;

/**
 * Turns the rows of ConfigSchemas into form values and back, and works out which keys of a file the
 * form changed. Only keys the user changed are written, so everything else in the file stays as it
 * is (other keys, comments, a newer version of the file somebody else saved meanwhile).
 */
final class ConfigForm
{
    /** The options of a true/false field: an empty value leaves the key out of the file (the plugin's default). */
    public const BOOL_OPTIONS = ['' => 'Default', 'true' => 'On', 'false' => 'Off'];

    /** The form value of a row, from its current value in the file. */
    public static function toForm(array $row): string|array|null
    {
        $v = $row['value'];
        if (!$row['present']) {
            return $row['kind'] === 'bool' ? '' : null;
        }

        return match ($row['kind']) {
            'bool' => $v ? 'true' : 'false',
            'number' => self::number($v),
            'list:string' => implode("\n", array_map('strval', (array) $v)),
            'list:number' => implode(', ', array_map([self::class, 'number'], (array) $v)),
            default => (string) $v,
        };
    }

    /**
     * What the form value means for the file.
     *
     * @return array{0: string, 1: mixed} ["keep"], ["unset"], ["set", value] or ["error", message]
     */
    public static function fromForm(array $row, mixed $state): array
    {
        $kind = $row['kind'];
        $empty = $state === null || $state === '' || $state === [];
        if ($kind === 'bool') {
            return match ((string) $state) {
                'true' => ['set', true],
                'false' => ['set', false],
                default => ['unset', null],
            };
        }
        if ($empty || (is_string($state) && trim($state) === '' && $kind !== 'string')) {
            return ['unset', null];
        }
        if ($kind === 'number') {
            return self::parseNumber(trim((string) $state), $row);
        }
        if ($kind === 'list:number') {
            $out = [];
            foreach (preg_split('/[\s,;]+/', trim((string) $state), -1, PREG_SPLIT_NO_EMPTY) as $part) {
                $n = self::parseNumber($part, $row);
                if ($n[0] === 'error') {
                    return $n;
                }
                $out[] = $n[1];
            }

            return ['set', $out];
        }
        if ($kind === 'list:string') {
            $lines = preg_split('/\R/', rtrim((string) $state, "\r\n"));

            return ['set', array_values($lines)];
        }

        return ['set', (string) $state];
    }

    /**
     * The edits to make: only for rows whose form value differs from what the file had when it was opened.
     *
     * @param  list<array<string, mixed>>  $rows  rows of the file as it was opened
     * @param  array<string, mixed>  $state  form values by field name ("f0", "f1", ...)
     * @return array{ops: list<array{path: string, op: string, value: mixed}>, errors: array<string, string>}
     */
    public static function changes(array $rows, array $state): array
    {
        $ops = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            $field = 'f' . $i;
            if (!array_key_exists($field, $state)) {
                continue;
            }
            $now = $state[$field];
            $was = self::toForm($row);
            if (self::same($now, $was)) {
                continue;
            }
            [$what, $value] = self::fromForm($row, $now);
            if ($what === 'error') {
                $errors[$field] = $value;
            } elseif ($what === 'unset') {
                if ($row['present']) {
                    $ops[] = ['path' => $row['path'], 'op' => 'remove', 'value' => null];
                }
            } else {
                $ops[] = ['path' => $row['path'], 'op' => 'set', 'value' => $value];
            }
        }

        return ['ops' => $ops, 'errors' => $errors];
    }

    /** Applies the edits to a file. Returns the new text. */
    public static function apply(string $toml, array $ops): string
    {
        $doc = new TomlDoc($toml);
        foreach ($ops as $op) {
            $op['op'] === 'remove' ? $doc->remove($op['path']) : $doc->set($op['path'], $op['value']);
        }

        return $doc->toString();
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return ($a ?? '') === ($b ?? '') || json_encode($a) === json_encode($b);
    }

    private static function number(mixed $v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }

        return TomlDoc::encode((float) $v);
    }

    /** @return array{0: string, 1: mixed} */
    private static function parseNumber(string $text, array $row): array
    {
        $t = str_replace(['_', ','], ['', '.'], $text);
        if (!is_numeric($t) || !is_finite((float) $t)) {
            return ['error', '"' . $text . '" is not a number'];
        }
        $floatLike = str_contains($t, '.') || stripos($t, 'e') !== false;
        // the file's own style wins: a key written 8.0 stays a float, 8 stays an int
        $present = $row['present'] && is_numeric($row['value'] ?? null);
        $float = $floatLike || ($present ? is_float($row['value']) : ($row['number'] ?? 'mixed') === 'float');
        if ($float) {
            return ['set', (float) $t];
        }

        return ['set', (int) $t];
    }
}
