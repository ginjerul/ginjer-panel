<?php

/**
 * Checks for the in-place toml reader/editor (no panel needed).
 *
 *   php tests/tomldoc-test.php
 */

require __DIR__ . '/../src/Services/TomlDoc.php';

use Ginjer\Network\Services\TomlDoc;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " -- $detail") . "\n";
    $failures += $ok ? 0 : 1;
}

function same(mixed $a, mixed $b): bool
{
    return json_encode($a) === json_encode($b);
}

// ---------------------------------------------------------------- reading

$src = <<<'TOML'
# a sword
name = "Long \"Sword\" # not a comment"   # a real comment
count = 1_000
neg = -5
ratio = 0.25
big = 1e3
on = true
list = ["a", "b # c", 'lit']
nums = [1.5, 2, 3.0]
multi = [
    "one",   # first
    # a whole comment line
    "two",
]
inline = { a = 1 }
when = 1979-05-27

[stats]
damage = 8.0  # per hit
speed = 1.6

[stats.deep]
x = 1

[[part]]
id = "a"

[[part]]
id = "b"

[extra]
literal = 'C:\path'
TOML;

$d = new TomlDoc($src);
check('string with escapes and a # inside', $d->get('name') === 'Long "Sword" # not a comment');
check('int with underscore', $d->get('count') === 1000);
check('negative int', $d->get('neg') === -5);
check('float', $d->get('ratio') === 0.25);
check('exponent float', $d->get('big') === 1000.0);
check('bool', $d->get('on') === true);
check('array of strings', same($d->get('list'), ['a', 'b # c', 'lit']));
check('mixed number array', same($d->get('nums'), [1.5, 2, 3.0]));
check('multi-line array with comments', same($d->get('multi'), ['one', 'two']));
check('date is present but not readable', $d->has('when') && !$d->readable('when'));
check('table keys are dotted', $d->get('stats.damage') === 8.0 && $d->get('stats.speed') === 1.6);
check('nested table', $d->get('stats.deep.x') === 1);
check('keys after a table array are in their own table', $d->get('extra.literal') === 'C:\path');
check('table array keys are marked, not editable', $d->inArray('part.id') && !$d->has('part.id'));
check('missing key', !$d->has('nope') && $d->get('nope') === null);
check('unchanged file writes back byte for byte', $d->toString() === $src);
check('inline table reads as an array', same($d->get('inline'), ['a' => 1]) && $d->get('inline.a') === 1);

// ---------------------------------------------------------------- editing

$d = new TomlDoc($src . "\n");
$d->set('stats.damage', 9.5);
check('set keeps the comment and spacing', str_contains($d->toString(), "damage = 9.5  # per hit\n"), $d->toString());
$d->set('multi', ['x', 'y']);
check('multi-line value is replaced by one line', str_contains($d->toString(), "multi = [\"x\", \"y\"]\ninline"), $d->toString());
check('rest of the file is untouched', str_contains($d->toString(), "# a sword\nname = ") && str_contains($d->toString(), "[[part]]\nid = \"b\""));
$d->set('name', "tab\there");
check('string escapes on write', str_contains($d->toString(), 'name = "tab\\there"   # a real comment'), $d->toString());
$d->set('on', false);
check('bool write', str_contains($d->toString(), "on = false\n"));
$d->set('stats.speed', 2.0);
check('whole float keeps its .0', str_contains($d->toString(), "speed = 2.0\n"));
$d->set('stats.count', 3);
check('new key goes after the table\'s last key, before the blank line', str_contains($d->toString(), "speed = 2.0\ncount = 3\n\n[stats.deep]"), $d->toString());
check('new key reads back', $d->get('stats.count') === 3);
$d->set('extra.more', 'z');
check('new key at the end of the last table', str_contains($d->toString(), "literal = 'C:\\path'\nmore = \"z\"\n"), $d->toString());
$d->set('fresh.sub.key', 1.5);
check('missing table is added at the end', str_ends_with($d->toString(), "more = \"z\"\n\n[fresh.sub]\nkey = 1.5\n"), $d->toString());
$d->set('top', 7);
check('root key goes before the first table, after the leading comments', str_contains($d->toString(), "# a sword\nname"), $d->toString());
check('root key is readable and ahead of tables', strpos($d->toString(), 'top = 7') < strpos($d->toString(), '[stats]'), $d->toString());
$d->remove('stats.speed');
check('remove drops the line', !$d->has('stats.speed') && !str_contains($d->toString(), 'speed ='));
$d->remove('multi');
check('remove drops a multi-line value', !str_contains($d->toString(), 'multi') && !str_contains($d->toString(), '"two"'), $d->toString());
$d->remove('nope');
check('removing a missing key does nothing', true);

$e = new TomlDoc('');
$e->set('a', 1);
$e->set('t.b', 'x');
check('works on an empty file', $e->toString() === "a = 1\n\n[t]\nb = \"x\"\n", json_encode($e->toString()));

$t = new TomlDoc("[stats]\ndamage = 1.0\n[other]\nx = 1\n");
$t->set('stats.reach', 3.2);
check('insert into a table with no blank line before the next', $t->toString() === "[stats]\ndamage = 1.0\nreach = 3.2\n[other]\nx = 1\n", json_encode($t->toString()));

$crlf = new TomlDoc("a = 1\r\n[t]\r\nb = 2\r\n");
$crlf->set('t.b', 5);
$crlf->set('t.c', 6);
check('CRLF line endings stay', $crlf->toString() === "a = 1\r\n[t]\r\nb = 5\r\nc = 6\r\n", json_encode($crlf->toString()));

$noNl = new TomlDoc("a = 1\n[t]\nb = 2");
$noNl->set('t.b', 3);
check('no newline at the end stays that way', $noNl->toString() === "a = 1\n[t]\nb = 3", json_encode($noNl->toString()));

check('encode: floats', TomlDoc::encode(5.0) === '5.0' && TomlDoc::encode(0.1) === '0.1' && TomlDoc::encode(-2.5) === '-2.5' && TomlDoc::encode(1e-13) === '0.0');
check('encode: arrays and strings', TomlDoc::encode(['a"b', 2, 1.5, true]) === '["a\\"b", 2, 1.5, true]');

// inline tables: { name = "x", volume = 1.0 }
$snd = new TomlDoc("[sound]\nshoot = { name = \"xc:a.b\", volume = 1.0, pitch = 1 }  # shot\nempty = { }\nplain = 3\n");
check('inline table: keys read', $snd->get('sound.shoot.name') === 'xc:a.b' && $snd->get('sound.shoot.volume') === 1.0 && $snd->has('sound.shoot.pitch'));
check('inline table: missing key', !$snd->has('sound.shoot.nope') && !$snd->has('sound.plain.x'));
$snd->set('sound.shoot.volume', 0.5);
check('inline table: one key changes, the rest and the comment stay', str_contains($snd->toString(), 'shoot = { name = "xc:a.b", volume = 0.5, pitch = 1 }  # shot'), $snd->toString());
$snd->set('sound.shoot.range', 40);
check('inline table: a new key is added inside it', str_contains($snd->toString(), 'pitch = 1, range = 40 }  # shot'), $snd->toString());
$snd->remove('sound.shoot.pitch');
check('inline table: a key is removed from inside it', str_contains($snd->toString(), 'volume = 0.5, range = 40 }') && !str_contains($snd->toString(), 'pitch'), $snd->toString());

// a written file must read back the same
$rt = new TomlDoc('');
$values = ['s' => "line1\nline2 \\ \"q\" é", 'i' => -12, 'f' => 0.125, 'b' => true, 'arr' => ['a', 'b,c'], 'nums' => [1, 2.5]];
foreach ($values as $k => $v) {
    $rt->set($k, $v);
}
$back = new TomlDoc($rt->toString());
$ok = true;
foreach ($values as $k => $v) {
    $ok = $ok && same($back->get($k), $v);
}
check('values survive a write and read', $ok, $rt->toString());

// ---------------------------------------------------------------- real files, against Python's tomllib

$dir = __DIR__ . '/fixtures/toml';
$expected = json_decode(file_get_contents("$dir/expected.json"), true);
foreach ($expected as $file => $flat) {
    $text = file_get_contents("$dir/$file");
    $doc = new TomlDoc($text);
    check("$file: writes back unchanged", $doc->toString() === $text);
    $bad = [];
    foreach ($flat as $path => $want) {
        if (!$doc->has($path)) {
            $bad[] = "$path missing";

            continue;
        }
        if (!$doc->readable($path)) {
            if (!is_array($want) || array_filter($want, 'is_array') === []) {
                $bad[] = "$path unreadable";
            }

            continue;
        }
        $got = $doc->get($path);
        $match = is_float($want) || is_int($want) ? (is_int($got) || is_float($got)) && abs($got - $want) < 1e-9 && is_float($got) === is_float($want) : same($got, $want);
        if (!$match) {
            $bad[] = "$path: " . json_encode($got) . ' != ' . json_encode($want);
        }
    }
    check("$file: " . count($flat) . ' values read the same as tomllib', $bad === [], implode('; ', array_slice($bad, 0, 5)));
    // setting every value to itself must leave the values unchanged (the text can change, e.g. wrapped arrays)
    $copy = new TomlDoc($text);
    foreach ($doc->paths() as $path) {
        if ($doc->readable($path)) {
            $copy->set($path, $doc->get($path));
        }
    }
    $again = new TomlDoc($copy->toString());
    $diff = [];
    foreach ($doc->paths() as $path) {
        if ($doc->readable($path) && !same($again->get($path), $doc->get($path))) {
            $diff[] = $path;
        }
    }
    check("$file: rewriting every value keeps every value", $diff === [], implode(', ', array_slice($diff, 0, 5)));
}

echo $failures === 0 ? "\nAll passed\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
