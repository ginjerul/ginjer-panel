<?php

namespace Ginjer\Network\Services;

/**
 * Reads a toml file's simple values and changes single keys in place, keeping every comment,
 * blank line and the order of the file. It is not a full toml parser: it understands the layout
 * the xc / xv config files use ("key = value  # comment", [tables], [[table arrays]],
 * multi-line arrays) and leaves everything else untouched.
 *
 * Values inside [[table arrays]] are listed but marked, they are not edited here.
 */
final class TomlDoc
{
    /** @var list<string> */
    private array $lines;

    private string $eol;

    private bool $endsWithNewline;

    /**
     * Every key found, by its dotted path (table path + key). Each entry:
     * line/end (first and last line), prefix (text up to and including "= "), raw (the value text),
     * trailing (comment after the value, with its spacing), table (header line index or null),
     * inArray (true inside a [[table array]]).
     *
     * @var array<string, array{line: int, end: int, prefix: string, raw: string, trailing: string, table: ?int, inArray: bool}>
     */
    private array $entries = [];

    /** @var array<string, int> dotted table path => header line, for [tables] (not [[arrays]]) */
    private array $tables = [];

    /** @var list<int> line index of every [table] and [[table array]] header */
    private array $headers = [];

    public function __construct(string $toml)
    {
        $this->eol = str_contains($toml, "\r\n") ? "\r\n" : "\n";
        $this->endsWithNewline = $toml === '' || str_ends_with($toml, "\n");
        $text = str_replace("\r\n", "\n", $toml);
        if ($toml !== '' && $this->endsWithNewline) {
            $text = substr($text, 0, -1);
        }
        $this->lines = $toml === '' ? [] : explode("\n", $text);
        $this->scan();
    }

    public function toString(): string
    {
        if ($this->lines === []) {
            return '';
        }

        return implode($this->eol, $this->lines) . ($this->endsWithNewline ? $this->eol : '');
    }

    /** @return list<string> dotted paths of every key written in the file (not inside table arrays; an inline table counts as one key) */
    public function paths(): array
    {
        return array_keys(array_filter($this->entries, fn ($e) => !$e['inArray']));
    }

    /** True if the key is in the file, also as a key inside an inline table ({ a = 1 }). */
    public function has(string $path): bool
    {
        if (isset($this->entries[$path])) {
            return !$this->entries[$path]['inArray'];
        }

        return $this->inline($path) !== null;
    }

    /** True for a key inside a [[table array]]. */
    public function inArray(string $path): bool
    {
        return $this->entries[$path]['inArray'] ?? false;
    }

    /** The decoded value, or null if the key is missing or its value is too complex to read. */
    public function get(string $path): mixed
    {
        if (isset($this->entries[$path])) {
            if ($this->entries[$path]['inArray']) {
                return null;
            }
            [$ok, $value] = self::decode($this->entries[$path]['raw']);

            return $ok ? $value : null;
        }
        $in = $this->inline($path);

        return $in === null ? null : $in['value'];
    }

    /** Whether the value of a present key could be decoded. */
    public function readable(string $path): bool
    {
        if (isset($this->entries[$path])) {
            return !$this->entries[$path]['inArray'] && self::decode($this->entries[$path]['raw'])[0];
        }

        return $this->inline($path) !== null;
    }

    /** The value exactly as written in the file (the whole inline table for a key inside one). */
    public function raw(string $path): ?string
    {
        if (isset($this->entries[$path])) {
            return $this->entries[$path]['inArray'] ? null : $this->entries[$path]['raw'];
        }

        return $this->inline($path)['raw'] ?? null;
    }

    /** Sets a key, adding it (and its [table]) if it isn't in the file. Keeps the comment after the value. */
    public function set(string $path, mixed $value): void
    {
        if (!isset($this->entries[$path]) && ($in = $this->inlineParent($path)) !== null) {
            $in['table'] = self::putIn($in['table'], $in['rest'], $value);
            $this->setValue($in['entry'], $in['table']);

            return;
        }
        $this->setValue($path, $value);
    }

    /** Removes a key, the option falls back to its default. */
    public function remove(string $path): void
    {
        if (!isset($this->entries[$path]) && ($in = $this->inline($path)) !== null && $in['parent'] !== null) {
            $table = $in['parent']['table'];
            self::dropFrom($table, $in['parent']['rest']);
            $this->setValue($in['parent']['entry'], $table);

            return;
        }
        if (!$this->has($path)) {
            return;
        }
        $e = $this->entries[$path];
        $this->replaceLines($e['line'], $e['end'], []);
    }

    /**
     * A path that points into an inline table: the table's entry, the rest of the path and the value.
     *
     * @return ?array{entry: string, rest: list<string>, value: mixed, raw: string, parent: ?array{entry: string, rest: list<string>, table: array}}
     */
    private function inline(string $path): ?array
    {
        $found = $this->inlineParent($path);
        if ($found === null) {
            return null;
        }
        $cur = $found['table'];
        foreach ($found['rest'] as $k) {
            if (!is_array($cur) || !array_key_exists($k, $cur)) {
                return null;
            }
            $cur = $cur[$k];
        }

        return [
            'entry' => $found['entry'], 'rest' => $found['rest'], 'value' => $cur, 'raw' => $this->entries[$found['entry']]['raw'],
            'parent' => ['entry' => $found['entry'], 'rest' => $found['rest'], 'table' => $found['table']],
        ];
    }

    /** @return ?array{entry: string, rest: list<string>, table: array} */
    private function inlineParent(string $path): ?array
    {
        $parts = explode('.', $path);
        for ($n = count($parts) - 1; $n >= 1; $n--) {
            $entry = implode('.', array_slice($parts, 0, $n));
            $e = $this->entries[$entry] ?? null;
            if ($e === null || $e['inArray'] || !str_starts_with($e['raw'], '{')) {
                continue;
            }
            [$ok, $table] = self::decode($e['raw']);
            if (!$ok || !is_array($table)) {
                return null;
            }

            return ['entry' => $entry, 'rest' => array_slice($parts, $n), 'table' => $table];
        }

        return null;
    }

    private static function putIn(array $table, array $rest, mixed $value): array
    {
        $k = array_shift($rest);
        $table[$k] = $rest === [] ? $value : self::putIn(is_array($table[$k] ?? null) ? $table[$k] : [], $rest, $value);

        return $table;
    }

    private static function dropFrom(array &$table, array $rest): void
    {
        $k = array_shift($rest);
        if ($rest === []) {
            unset($table[$k]);
        } elseif (isset($table[$k]) && is_array($table[$k])) {
            self::dropFrom($table[$k], $rest);
        }
    }

    /** Writes the value of a key that is written in the file, or adds the key. */
    private function setValue(string $path, mixed $value): void
    {
        $text = self::encode($value);
        if (isset($this->entries[$path]) && !$this->entries[$path]['inArray']) {
            $e = $this->entries[$path];
            $this->replaceLines($e['line'], $e['end'], [$e['prefix'] . $text . $e['trailing']]);

            return;
        }
        [$tablePath, $key] = self::split($path);
        $line = self::keyText($key) . ' = ' . $text;
        $header = $tablePath === '' ? null : ($this->tables[$tablePath] ?? null);
        if ($tablePath !== '' && $header === null) {
            // the table isn't in the file yet: add it at the end
            $end = $this->lastContentLine(0, count($this->lines)) + 1;
            $block = ['', '[' . self::tableText($tablePath) . ']', $line];
            if ($this->lines === []) {
                array_shift($block);
            }
            $this->replaceLines($end, $end - 1, $block);

            return;
        }
        // insert after the last key (or header) of the table, before the blank lines and comments that follow it
        $from = $header === null ? 0 : $header + 1;
        $to = $this->tableEnd($header);
        $last = $header ?? -1;
        foreach ($this->entries as $e) {
            if (!$e['inArray'] && $e['table'] === $header && $e['end'] >= $from && $e['end'] < $to) {
                $last = max($last, $e['end']);
            }
        }
        if ($header === null && $last === -1) {
            // top of the file, before the first table: after any leading comment block
            $last = $this->leadingCommentEnd();
        }
        $this->replaceLines($last + 1, $last, [$line]);
    }

    // ---------------------------------------------------------------- scanning

    private function scan(): void
    {
        $this->entries = [];
        $this->tables = [];
        $this->headers = [];
        $table = [];
        $header = null;
        $inArray = false;
        $arrayTables = [];
        $count = count($this->lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $this->lines[$i];
            if (preg_match('/^\s*(\[\[?)\s*(.+?)\s*\]\]?\s*(#.*)?$/', $line, $m)) {
                $table = self::parsePath($m[2]);
                $name = implode('.', $table);
                $header = $i;
                $this->headers[] = $i;
                if ($m[1] === '[[') {
                    $arrayTables[$name] = true;
                    $inArray = true;
                } else {
                    // [a.b] under a [[a]] belongs to that array item
                    $inArray = false;
                    foreach ($arrayTables as $a => $_) {
                        if ($name === (string) $a || str_starts_with($name, $a . '.')) {
                            $inArray = true;
                            break;
                        }
                    }
                    if (!$inArray) {
                        $this->tables[$name] = $i;
                    }
                }

                continue;
            }
            if (!preg_match('/^(\s*)((?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[A-Za-z0-9_-]+)(?:\s*\.\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[A-Za-z0-9_-]+))*)(\s*=\s*)(.*)$/', $line, $m)) {
                continue;
            }
            $keyPath = array_merge($table, self::parsePath($m[2]));
            $prefix = $m[1] . $m[2] . $m[3];
            $valueText = $m[4];
            $end = $i;
            // a value that opens an array, inline table or multi-line string may continue on the next lines
            while (!self::complete($valueText) && $end + 1 < $count) {
                $end++;
                $valueText .= "\n" . $this->lines[$end];
            }
            // the comment after the value is on its last line
            $parts = explode("\n", $valueText);
            [$lastRaw, $trailing] = self::splitComment(array_pop($parts));
            $raw = trim(implode("\n", [...$parts, $lastRaw]));
            $this->entries[implode('.', $keyPath)] = [
                'line' => $i, 'end' => $end, 'prefix' => $prefix, 'raw' => $raw, 'trailing' => $trailing,
                'table' => $header, 'inArray' => $inArray,
            ];
            $i = $end;
        }
    }

    /** First line after the table that starts at $header (or after the root keys). */
    private function tableEnd(?int $header): int
    {
        $start = $header === null ? 0 : $header + 1;
        foreach ($this->headers as $h) {
            if ($h >= $start) {
                return $h;
            }
        }

        return count($this->lines);
    }

    /** Index of the last line that isn't blank. */
    private function lastContentLine(int $from, int $to): int
    {
        for ($i = $to - 1; $i >= $from; $i--) {
            if (trim($this->lines[$i]) !== '') {
                return $i;
            }
        }

        return $from - 1;
    }

    /** End of the comment block at the very top of the file (the line before the first key or table). */
    private function leadingCommentEnd(): int
    {
        $last = -1;
        foreach ($this->lines as $i => $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '#')) {
                $last = $t === '' ? $last : $i;

                continue;
            }
            break;
        }

        return $last;
    }

    /** @param  list<string>  $new */
    private function replaceLines(int $from, int $to, array $new): void
    {
        array_splice($this->lines, $from, max(0, $to - $from + 1), $new);
        $this->scan();
    }

    // ---------------------------------------------------------------- paths

    /** @return list<string> */
    private static function parsePath(string $text): array
    {
        $parts = [];
        $len = strlen($text);
        $cur = '';
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($c === '"' || $c === "'") {
                $end = $c;
                $j = $i + 1;
                $s = '';
                while ($j < $len && $text[$j] !== $end) {
                    if ($end === '"' && $text[$j] === '\\' && $j + 1 < $len) {
                        $s .= $text[$j] . $text[$j + 1];
                        $j += 2;

                        continue;
                    }
                    $s .= $text[$j++];
                }
                $cur .= $end === '"' ? self::unescape($s) : $s;
                $i = $j;
            } elseif ($c === '.') {
                $parts[] = $cur;
                $cur = '';
            } elseif (!ctype_space($c)) {
                $cur .= $c;
            }
        }
        $parts[] = $cur;

        return $parts;
    }

    /** @return array{0: string, 1: string} table path and key of a dotted path (keys with dots are not supported) */
    private static function split(string $path): array
    {
        $pos = strrpos($path, '.');

        return $pos === false ? ['', $path] : [substr($path, 0, $pos), substr($path, $pos + 1)];
    }

    private static function keyText(string $key): string
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $key) ? $key : self::string($key);
    }

    private static function tableText(string $path): string
    {
        return implode('.', array_map([self::class, 'keyText'], explode('.', $path)));
    }

    // ---------------------------------------------------------------- values

    /** Splits "value   # comment" at the comment, keeping the spacing in the comment part. */
    private static function splitComment(string $text): array
    {
        $in = null;
        $esc = false;
        $triple = null;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($triple !== null) {
                if (substr($text, $i, 3) === $triple) {
                    $triple = null;
                    $i += 2;
                }

                continue;
            }
            if ($in !== null) {
                if ($esc) {
                    $esc = false;
                } elseif ($c === '\\' && $in === '"') {
                    $esc = true;
                } elseif ($c === $in) {
                    $in = null;
                }

                continue;
            }
            if (substr($text, $i, 3) === '"""' || substr($text, $i, 3) === "'''") {
                $triple = substr($text, $i, 3);
                $i += 2;
            } elseif ($c === '"' || $c === "'") {
                $in = $c;
            } elseif ($c === '#') {
                $before = rtrim(substr($text, 0, $i));

                return [$before, substr($text, strlen($before))];
            }
        }

        return [rtrim($text), substr($text, strlen(rtrim($text)))];
    }

    /** Whether the brackets and strings of a value text are closed (comments after # are ignored). */
    private static function complete(string $text): bool
    {
        $depth = 0;
        $in = null;
        $esc = false;
        $triple = null;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($triple !== null) {
                if (substr($text, $i, 3) === $triple) {
                    $triple = null;
                    $i += 2;
                }

                continue;
            }
            if ($in !== null) {
                if ($esc) {
                    $esc = false;
                } elseif ($c === '\\' && $in === '"') {
                    $esc = true;
                } elseif ($c === $in || $c === "\n") {
                    $in = null; // a plain string ends at its quote (or the line, if it's broken)
                }

                continue;
            }
            if ($c === '#') {
                while ($i < $len && $text[$i] !== "\n") {
                    $i++;
                }
            } elseif (substr($text, $i, 3) === '"""' || substr($text, $i, 3) === "'''") {
                $triple = substr($text, $i, 3);
                $i += 2;
            } elseif ($c === '"' || $c === "'") {
                $in = $c;
            } elseif ($c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ']' || $c === '}') {
                $depth--;
            }
        }

        return $depth <= 0 && $in === null && $triple === null;
    }

    /**
     * Decodes a toml value: strings, numbers, booleans and arrays of those (inline tables and
     * dates are not decoded).
     *
     * @return array{0: bool, 1: mixed} ok and the value
     */
    public static function decode(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [false, null];
        }
        if ($raw === 'true' || $raw === 'false') {
            return [true, $raw === 'true'];
        }
        if ($raw[0] === '"' || $raw[0] === "'") {
            return self::decodeString($raw);
        }
        if ($raw[0] === '[') {
            return self::decodeArray($raw);
        }
        if ($raw[0] === '{') {
            return self::decodeInline($raw);
        }
        $n = str_replace('_', '', $raw);
        if (preg_match('/^[+-]?(0|[1-9][0-9]*)$/', $n)) {
            return [true, (int) $n];
        }
        if (preg_match('/^[+-]?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $n)) {
            return [true, (float) $n];
        }
        if (preg_match('/^0x[0-9a-fA-F]+$/', $n)) {
            return [true, hexdec(substr($n, 2))];
        }
        if (in_array($n, ['inf', '+inf', '-inf', 'nan', '+nan', '-nan'], true)) {
            return [true, $n === '-inf' ? -INF : (str_contains($n, 'nan') ? NAN : INF)];
        }

        return [false, null];
    }

    /** @return array{0: bool, 1: mixed} */
    private static function decodeString(string $raw): array
    {
        if (str_starts_with($raw, '"""') || str_starts_with($raw, "'''")) {
            $q = substr($raw, 0, 3);
            if (strlen($raw) < 6 || !str_ends_with($raw, $q)) {
                return [false, null];
            }
            $body = substr($raw, 3, -3);
            $body = preg_replace('/^\n/', '', $body);

            return [true, $q === '"""' ? self::unescape($body) : $body];
        }
        $q = $raw[0];
        if (strlen($raw) < 2 || substr($raw, -1) !== $q) {
            return [false, null];
        }
        $body = substr($raw, 1, -1);
        if ($q === "'") {
            return [str_contains($body, "'") ? false : true, $body];
        }
        // an unescaped quote inside means this isn't one plain string
        if (preg_match('/(?<!\\\\)(\\\\\\\\)*"/', $body)) {
            return [false, null];
        }

        return [true, self::unescape($body)];
    }

    /** @return array{0: bool, 1: mixed} */
    private static function decodeArray(string $raw): array
    {
        if (!str_ends_with($raw, ']')) {
            return [false, null];
        }
        $items = self::splitItems(substr($raw, 1, -1));
        $out = [];
        foreach ($items as $item) {
            if (trim($item) === '') {
                continue; // trailing comma or empty array
            }
            [$ok, $v] = self::decode($item);
            if (!$ok) {
                return [false, null];
            }
            $out[] = $v;
        }

        return [true, $out];
    }

    /** An inline table { a = 1, b = "x" } as an array keyed by name. @return array{0: bool, 1: mixed} */
    private static function decodeInline(string $raw): array
    {
        if (!str_ends_with($raw, '}')) {
            return [false, null];
        }
        $out = [];
        foreach (self::splitItems(substr($raw, 1, -1)) as $item) {
            if (trim($item) === '') {
                continue;
            }
            if (!preg_match('/^\s*((?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[A-Za-z0-9_-]+))\s*=\s*(.+?)\s*$/s', $item, $m)) {
                return [false, null];
            }
            [$ok, $v] = self::decode($m[2]);
            if (!$ok) {
                return [false, null];
            }
            $out[self::parsePath($m[1])[0]] = $v;
        }

        return [true, $out];
    }

    /**
     * The comma separated parts of the inside of an array or inline table (commas inside strings or
     * nested brackets don't split; # comments run to the end of their line and are dropped).
     *
     * @return list<string>
     */
    private static function splitItems(string $inner): array
    {
        $items = [];
        $cur = '';
        $depth = 0;
        $in = null;
        $esc = false;
        $len = strlen($inner);
        for ($i = 0; $i < $len; $i++) {
            $c = $inner[$i];
            if ($in !== null) {
                $cur .= $c;
                if ($esc) {
                    $esc = false;
                } elseif ($c === '\\' && $in === '"') {
                    $esc = true;
                } elseif ($c === $in) {
                    $in = null;
                }

                continue;
            }
            if ($c === '#') {
                while ($i < $len && $inner[$i] !== "\n") {
                    $i++;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $in = $c;
                $cur .= $c;
            } elseif ($c === '[' || $c === '{') {
                $depth++;
                $cur .= $c;
            } elseif ($c === ']' || $c === '}') {
                $depth--;
                $cur .= $c;
            } elseif ($c === ',' && $depth === 0) {
                $items[] = $cur;
                $cur = '';
            } else {
                $cur .= $c;
            }
        }
        $items[] = $cur;

        return $items;
    }

    private static function unescape(string $s): string
    {
        return preg_replace_callback('/\\\\(u[0-9a-fA-F]{4}|U[0-9a-fA-F]{8}|.)/s', function ($m) {
            $c = $m[1];
            return match (true) {
                $c === 'n' => "\n",
                $c === 't' => "\t",
                $c === 'r' => "\r",
                $c === 'b' => "\x08",
                $c === 'f' => "\x0c",
                $c === '"' => '"',
                $c === '\\' => '\\',
                $c[0] === 'u' || $c[0] === 'U' => mb_chr((int) hexdec(substr($c, 1)), 'UTF-8'),
                default => $m[0],
            };
        }, $s);
    }

    /** Writes a value as toml: strings in quotes, floats always with a decimal point, arrays on one line. */
    public static function encode(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (is_nan($value)) {
                return 'nan';
            }
            if (is_infinite($value)) {
                return $value > 0 ? 'inf' : '-inf';
            }
            $s = rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
            if ($s === '' || $s === '-') {
                $s = '0';
            }

            return str_contains($s, '.') ? $s : $s . '.0';
        }
        if (is_array($value)) {
            if ($value !== [] && !array_is_list($value)) {
                $pairs = [];
                foreach ($value as $k => $v) {
                    $pairs[] = self::keyText((string) $k) . ' = ' . self::encode($v);
                }

                return '{ ' . implode(', ', $pairs) . ' }';
            }

            return '[' . implode(', ', array_map([self::class, 'encode'], array_values($value))) . ']';
        }

        return self::string((string) $value);
    }

    private static function string(string $s): string
    {
        $out = '"';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            $o = ord($c);
            $out .= match (true) {
                $c === '\\' => '\\\\',
                $c === '"' => '\\"',
                $c === "\n" => '\\n',
                $c === "\r" => '\\r',
                $c === "\t" => '\\t',
                $o < 0x20 || $o === 0x7f => sprintf('\\u%04x', $o),
                default => $c,
            };
        }

        return $out . '"';
    }
}
