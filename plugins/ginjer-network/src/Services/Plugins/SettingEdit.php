<?php

namespace Ginjer\Network\Services\Plugins;

use Ginjer\Network\Services\YamlScalarEditor;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Changes one setting of one plugin's YAML config, safely, on plain text (no panel, no Wings).
 *
 * The edit keeps every comment and the order of the file (YamlScalarEditor), but that editor only
 * understands block-style "key: value" lines. So after editing, the result is parsed again and
 * compared with the original parsed with just that key changed: if they differ in any way, the edit
 * is refused and nothing is written. A miss that quietly did nothing, or touched something else,
 * can't get through.
 *
 * The value's type comes from what's there now: a true/false setting takes yes/no/on/off/true/false,
 * a number takes a number, text stays text. Lists, sections and anything but .yml are refused.
 */
final class SettingEdit
{
    /** @return list<string> */
    public static function fileProblems(string $path): array
    {
        $problems = [];
        if (!preg_match('/\.ya?ml$/i', $path)) {
            $problems[] = 'Only .yml configs can be edited here (this one is ' . (pathinfo($path, PATHINFO_EXTENSION) ?: 'not a config') . '): use the file manager for it.';
        }
        if (str_contains($path, '..') || !str_starts_with($path, 'plugins/')) {
            $problems[] = 'Only files in plugins/ can be edited here.';
        }

        return $problems;
    }

    /**
     * What a key holds right now.
     *
     * @return array{status: 'ok'|'missing'|'unsupported'|'invalid', type?: string, value?: string, note?: string}
     */
    public static function inspect(string $content, string $key): array
    {
        try {
            $data = Yaml::parse($content);
        } catch (Throwable $exception) {
            return ['status' => 'invalid', 'note' => 'This file isn\'t valid YAML, so it isn\'t edited: ' . strtok($exception->getMessage(), "\n")];
        }
        if (!is_array($data)) {
            return ['status' => 'invalid', 'note' => 'This file has no settings in it.'];
        }
        $node = $data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return ['status' => 'missing', 'note' => "No setting called $key in this file."];
            }
            $node = $node[$part];
        }
        if ($node === null) {
            return ['status' => 'unsupported', 'note' => "$key has no value: it's a list or section waiting for entries. Those aren't edited here: use the file manager."];
        }
        if (is_array($node)) {
            return ['status' => 'unsupported', 'note' => "$key is a list or a section, not a single value. Lists aren't edited here: use the file manager."];
        }

        return ['status' => 'ok', 'type' => self::typeOf($node), 'value' => self::show($node)];
    }

    /**
     * @return array{ok: bool, content?: string, note?: string, old?: string, new?: string}
     */
    public static function apply(string $content, string $key, string $input): array
    {
        $now = self::inspect($content, $key);
        if ($now['status'] !== 'ok') {
            return ['ok' => false, 'note' => $now['note'] ?? 'Not editable.'];
        }
        $typed = self::typed($input, $now['type']);
        if ($typed['error'] !== null) {
            return ['ok' => false, 'note' => $typed['error']];
        }

        $editor = (new YamlScalarEditor($content))->set($key, $typed['value']);
        if ($editor->missing() !== []) {
            return ['ok' => false, 'note' => "Couldn't find $key by its lines (the file may use a style this editor doesn't read): use the file manager."];
        }
        $new = $editor->content();

        // the proof: parsed again, the file equals the old one with this one key changed
        try {
            $expected = Yaml::parse($content);
            $path = explode('.', $key);
            $node = &$expected;
            foreach ($path as $part) {
                $node = &$node[$part];
            }
            $node = $typed['value'];
            unset($node);
            $got = Yaml::parse($new);
        } catch (Throwable $exception) {
            return ['ok' => false, 'note' => 'The edited file wouldn\'t parse, so nothing was changed: ' . strtok($exception->getMessage(), "\n")];
        }
        if ($got !== $expected) {
            return ['ok' => false, 'note' => 'Editing this line would change more than the one setting, so nothing was changed. Use the file manager for this one.'];
        }

        return ['ok' => true, 'content' => $new, 'old' => $now['value'], 'new' => self::show($typed['value'])];
    }

    /** @return array{value: mixed, error: ?string} */
    public static function typed(string $input, string $type): array
    {
        $input = trim($input);
        switch ($type) {
            case 'bool':
                $v = strtolower($input);
                if (in_array($v, ['true', 'yes', 'on', '1'], true)) {
                    return ['value' => true, 'error' => null];
                }
                if (in_array($v, ['false', 'no', 'off', '0'], true)) {
                    return ['value' => false, 'error' => null];
                }

                return ['value' => null, 'error' => 'This setting is true or false.'];
            case 'int':
                return preg_match('/^-?\d+$/', $input) ? ['value' => (int) $input, 'error' => null] : ['value' => null, 'error' => 'This setting is a whole number.'];
            case 'float':
                return is_numeric($input) ? ['value' => (float) $input, 'error' => null] : ['value' => null, 'error' => 'This setting is a number.'];
            default:
                if (str_contains($input, "\n")) {
                    return ['value' => null, 'error' => 'Text settings are one line here.'];
                }

                return ['value' => $input, 'error' => null];
        }
    }

    private static function typeOf(mixed $v): string
    {
        return match (true) {
            is_bool($v) => 'bool',
            is_int($v) => 'int',
            is_float($v) => 'float',
            default => 'string',
        };
    }

    private static function show(mixed $v): string
    {
        return match (true) {
            is_bool($v) => $v ? 'true' : 'false',
            default => (string) $v,
        };
    }
}
