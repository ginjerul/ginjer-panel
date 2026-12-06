<?php

namespace Ginjer\Network\Services\Plugins;

/**
 * Finds the settings a plugin's own config file says affect performance: it reads the comment
 * block above every setting and keeps the ones where the author wrote about lag, TPS, CPU or
 * performance ("Disable this to reduce server lag."). That way the advice works for any plugin,
 * and rests on the plugin author's words, which are shown with it, not on this panel's memory.
 *
 * A value is only proposed when the comment says so outright about a true/false setting
 * ("disable this to reduce lag"); for numbers and everything else the hint just points at the
 * setting and leaves the choice to you.
 */
final class ConfigHints
{
    /** A longer comment block is usually a header or a section's introduction. */
    private const MAX_LINES = 8;

    /** A comment is about performance when it says one of these. */
    private const TOPIC = '/\b(lags?|laggy|lagging|performance|cpu|tps|mspt|expensive|intensive|overhead|slow(?:s| down|er)?|heavy|resource[- ]hungry|load on the server)\b/i';

    /** "Disable this to reduce lag", "set to false to improve performance" (one sentence at a time). */
    private const TURN_OFF = '/\b(disable|turn off|set (?:this |it )?to false|setting (?:this |it )?to false)\b[^.\n]*\b(lags?|performance|cpu|tps|mspt|overhead)/i';

    /** "Enable this to improve performance". */
    private const TURN_ON = '/\b(enable|turn on|set (?:this |it )?to true|setting (?:this |it )?to true)\b[^.\n]*\b(performance|reduce lag|less lag|cpu|tps|mspt)/i';

    /** A negation before the verb flips what a sentence advises: "Do not disable this", "never turn off". */
    private const NEGATED = '/(\bnot\b|n\'t|\bnever\b|\bavoid\b|\bwithout\b|\bcannot\b)[^.]*$/i';

    /** @return list<array{key: string, value: string, comment: string, suggest: ?string}> */
    public static function scan(string $yaml, int $max = 25): array
    {
        $hints = [];
        $comment = [];
        $stack = []; // [indent, key]
        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            $trim = ltrim($line);
            if ($trim === '') {
                $comment = [];

                continue;
            }
            if (str_starts_with($trim, '#')) {
                $text = trim(ltrim($trim, '# '));
                if ($text !== '' && !preg_match('/^[-=#~*_]{3,}$/', $text)) {
                    $comment[] = $text;
                }

                continue;
            }
            if (!preg_match('/^(\s*)([^\s:#\-][^:#]*?|"[^"]+"|\'[^\']+\'):\s*(.*?)\s*$/', $line, $m)) {
                $comment = [];

                continue;
            }
            $indent = strlen($m[1]);
            $key = trim($m[2], '"\'');
            while ($stack !== [] && end($stack)[0] >= $indent) {
                array_pop($stack);
            }
            $value = $m[3];
            if ($value === '' || str_starts_with($value, '#')) {
                $stack[] = [$indent, $key]; // a section
                // the comment above a section describes the whole section: keep it for the first setting? no: drop it
                $comment = [];

                continue;
            }
            if ($comment !== [] && count($hints) < $max) {
                $text = implode(' ', $comment);
                // a file's header (links, credits) or a long block isn't about the one setting below it
                if (count($comment) <= self::MAX_LINES && !preg_match('#https?://#i', $text) && preg_match(self::TOPIC, $text)) {
                    $path = implode('.', [...array_column($stack, 1), $key]);
                    $scalar = trim(preg_replace('/\s+#.*$/', '', $value), '"\'');
                    $hints[] = ['key' => $path, 'value' => $scalar, 'comment' => mb_strimwidth($text, 0, 300, '…'), 'suggest' => self::suggest($scalar, $text)];
                }
            }
            $comment = [];
        }

        return $hints;
    }

    private static function suggest(string $value, string $comment): ?string
    {
        $bool = strtolower($value);
        if (!in_array($bool, ['true', 'false'], true)) {
            return null;
        }
        $advises = function (string $pattern) use ($comment): bool {
            foreach (preg_split('/(?<=[.!?])\s+/', $comment) ?: [] as $sentence) {
                // one sentence at a time, so "X. Disable this to reduce lag." is read as it was written
                if (preg_match($pattern, $sentence, $m, PREG_OFFSET_CAPTURE) && !preg_match(self::NEGATED, substr($sentence, 0, $m[0][1]) . ' ')) {
                    return true;
                }
            }

            return false;
        };
        $off = $advises(self::TURN_OFF);
        $on = $advises(self::TURN_ON);
        if ($bool === 'true' && $off && !$on) {
            return 'false';
        }
        if ($bool === 'false' && $on && !$off) {
            return 'true';
        }

        return null;
    }
}
