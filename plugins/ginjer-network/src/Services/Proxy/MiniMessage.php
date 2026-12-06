<?php

namespace Ginjer\Network\Services\Proxy;

/**
 * A preview of Velocity's MOTD (MiniMessage) as HTML: colours (named and #rrggbb), bold, italic,
 * underline, strikethrough, reset and new lines. Anything else (hover and click events, fonts,
 * gradients beyond their first colour) is left as it was typed, which is also what you'd notice
 * first in game. It only ever escapes text, so nothing typed here reaches the page as markup.
 */
final class MiniMessage
{
    public const COLORS = [
        'black' => '#000000', 'dark_blue' => '#0000aa', 'dark_green' => '#00aa00', 'dark_aqua' => '#00aaaa', 'dark_red' => '#aa0000',
        'dark_purple' => '#aa00aa', 'gold' => '#ffaa00', 'gray' => '#aaaaaa', 'dark_gray' => '#555555', 'blue' => '#5555ff',
        'green' => '#55ff55', 'aqua' => '#55ffff', 'red' => '#ff5555', 'light_purple' => '#ff55ff', 'yellow' => '#ffff55', 'white' => '#ffffff',
    ];

    private const DECORATIONS = [
        'bold' => 'font-weight:700', 'b' => 'font-weight:700', 'italic' => 'font-style:italic', 'i' => 'font-style:italic', 'em' => 'font-style:italic',
        'underlined' => 'text-decoration:underline', 'u' => 'text-decoration:underline', 'strikethrough' => 'text-decoration:line-through', 'st' => 'text-decoration:line-through',
    ];

    public static function html(string $text): string
    {
        $stack = []; // [tag name, css]
        $out = '';
        $parts = preg_split('/(<[^<>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            if (!preg_match('/^<(\/?)([^<>]*)>$/', $part, $m)) {
                $out .= self::span($stack, $part);

                continue;
            }
            [$closing, $body] = [$m[1] === '/', trim($m[2])];
            $name = strtolower(explode(':', ltrim($body, '!'), 2)[0]);

            if ($closing) {
                $popped = false;
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i][0] === $name || ($name === 'color' && str_starts_with($stack[$i][0], 'color')) || ($name === 'gradient' && $stack[$i][0] === 'gradient')) {
                        array_splice($stack, $i, 1);
                        $popped = true;
                        break;
                    }
                }
                if (!$popped && self::style($name) === null) {
                    $out .= self::span($stack, $part); // not a tag we know: shown as typed
                }

                continue;
            }
            if ($name === 'reset') {
                $stack = [];
            } elseif ($name === 'newline' || $name === 'br') {
                $out .= '<br>';
            } elseif (($css = self::style($body)) !== null) {
                $stack[] = [$name, $css];
            } else {
                $out .= self::span($stack, $part); // not a tag we know: shown as typed
            }
        }

        return $out;
    }

    /** The CSS of a tag like "red", "#09add3", "color:#fff", "bold" or "gradient:red:blue", or null. */
    private static function style(string $body): ?string
    {
        $lower = strtolower($body);
        if (isset(self::DECORATIONS[$lower])) {
            return self::DECORATIONS[$lower];
        }
        if (isset(self::COLORS[$lower])) {
            return 'color:' . self::COLORS[$lower];
        }
        if (preg_match('/^#([0-9a-f]{6})$/', $lower, $m)) {
            return 'color:#' . $m[1];
        }
        if (preg_match('/^(?:color|colour|c):(.+)$/', $lower, $m)) {
            return self::style($m[1]);
        }
        if (preg_match('/^gradient(?::(.+))?$/', $lower, $m)) {
            $first = explode(':', $m[1] ?? 'white')[0];

            return self::style($first) ?? 'color:#ffffff';
        }

        return null;
    }

    /** @param list<array{0: string, 1: string}> $stack */
    private static function span(array $stack, string $text): string
    {
        $escaped = str_replace(["\r\n", "\n"], '<br>', htmlspecialchars($text, ENT_QUOTES)); // a line break typed in the editor

        return $stack === [] ? $escaped : '<span style="' . implode(';', array_column($stack, 1)) . '">' . $escaped . '</span>';
    }
}
