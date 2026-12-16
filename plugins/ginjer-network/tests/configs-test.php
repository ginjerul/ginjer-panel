<?php

/**
 * Checks for the config schemas and the form rows (no panel needed).
 *
 *   php tests/configs-test.php
 */

require __DIR__ . '/../src/Services/TomlDoc.php';
require __DIR__ . '/../src/Services/ConfigSchemas.php';
require __DIR__ . '/../src/Services/ConfigForm.php';

use Ginjer\Network\Services\ConfigForm;
use Ginjer\Network\Services\ConfigSchemas;
use Ginjer\Network\Services\TomlDoc;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " -- $detail") . "\n";
    $failures += $ok ? 0 : 1;
}

$schemas = new ConfigSchemas();
$index = $schemas->index();
check('the bundled schemas are there', count($index) >= 15, 'found ' . count($index));
foreach ($index as $e) {
    $file = __DIR__ . '/../resources/schemas/' . $e['schema'];
    check($e['schema'] . ' is valid json with properties', is_file($file) && is_array(json_decode(file_get_contents($file), true)['properties'] ?? null));
}

// path -> schema
$map = [
    'plugins/xc/swords/example_longsword.toml' => 'xc-swords',
    'plugins/xc/swords/presets/heavy.toml' => 'xc-swords',
    '/plugins/xc/custom_armor/aod_x.toml' => 'xc-custom_armor',
    'plugins/xv/vehicle/debug_cannon.toml' => 'xv-vehicle',
    'plugins/xc/config.toml' => 'xc-config',
    'plugins/xv/config.toml' => 'xv-config',
    'plugins/xc/gun/a.toml' => 'xc-gun',
];
foreach ($map as $path => $id) {
    check("$path -> $id", ($schemas->forPath($path)['id'] ?? null) === $id, json_encode($schemas->forPath($path)['id'] ?? null));
}
foreach (['plugins/xc/presets/p.toml', 'plugins/xc/unknown_folder/a.toml', 'plugins/other/a.toml', 'server.properties', 'plugins/xc/swords/a.yml', 'plugins/xc/swords/'] as $path) {
    check("$path has no schema", $schemas->forPath($path) === null);
}
check('folders lists the editable folders', in_array('plugins/xc/swords', array_column($schemas->folders(), 'dir'), true) && in_array('plugins/xv/vehicle', array_column($schemas->folders(), 'dir'), true));

// rows for a real sword file
$dir = __DIR__ . '/fixtures/toml';
$sword = new TomlDoc(file_get_contents("$dir/example_longsword.toml"));
$rows = $schemas->rows($schemas->forPath('plugins/xc/swords/x.toml')['data'], $sword);
$by = array_column($rows, null, 'path');
check('sword: a set value is a present row', ($by['stats.damage']['present'] ?? false) && $by['stats.damage']['value'] === 8.0 && $by['stats.damage']['kind'] === 'number');
check('sword: a documented option that is commented out is an empty row', isset($by['stats.stamina_cost']) && !$by['stats.stamina_cost']['present'] && $by['stats.stamina_cost']['description'] !== '');
check('sword: a string row', ($by['item.name']['kind'] ?? '') === 'string' && $by['item.name']['value'] === '&fLongsword');
check('sword: a list of strings', ($by['item.lore']['kind'] ?? '') === 'list:string');
check('sword: a bool', ($by['stats.unbreakable']['kind'] ?? '') === 'bool' && $by['stats.unbreakable']['value'] === false);
check('sword: no row for extends', !isset($by['extends']));
check('sword: one row per path', count($rows) === count($by));
$sections = array_values(array_unique(array_column($rows, 'section')));
check('sword: tables come in file order ([item] first)', $sections[0] === 'item' && array_search('stats', $sections, true) < array_search('damage_type', $sections, true), json_encode($sections));
$statsRows = array_values(array_filter($rows, fn ($r) => $r['section'] === 'stats'));
$firstUnset = null;
foreach ($statsRows as $i => $r) {
    if (!$r['present']) {
        $firstUnset ??= $i;
    } elseif ($firstUnset !== null) {
        check('sword: set keys come before unset ones', false, $r['path']);
        break;
    }
}
check('sword: set keys come before unset ones', true);

// gun sounds are inline tables: { name = ..., volume = ..., pitch = ... }
$gun = new TomlDoc(file_get_contents("$dir/example_musket.toml"));
$rows = $schemas->rows($schemas->forPath('plugins/xc/gun/x.toml')['data'], $gun);
$by = array_column($rows, null, 'path');
check('gun: a key inside an inline table has a row', ($by['sound.empty.volume']['present'] ?? false) && $by['sound.empty.volume']['value'] === 1.0);
check('gun: the inline table itself has no row', !isset($by['sound.empty']));

// vehicle: [[element]] tables are not rows
$veh = new TomlDoc(file_get_contents("$dir/debug_multi_turret.toml"));
$rows = $schemas->rows($schemas->forPath('plugins/xv/vehicle/x.toml')['data'], $veh);
check('vehicle: table array keys are not rows', array_filter($rows, fn ($r) => str_starts_with($r['path'], 'element')) === []);
check('vehicle: top level keys are rows', in_array('name', array_column($rows, 'path'), true));

// no schema: only what the file has
$plain = new TomlDoc("a = 1\n[t]\nb = \"x\"\nc = [1, 2]\nd = { x = 1 }\n");
$rows = $schemas->rows(null, $plain);
check('no schema: a row for each key in the file', array_column($rows, 'path') === ['a', 't.b', 't.c'], json_encode(array_column($rows, 'path')));
check('no schema: kinds from the values', array_column($rows, 'kind') === ['number', 'string', 'list:number'], json_encode(array_column($rows, 'kind')));

// every readable key of every fixture shows up exactly once
$folders = ['example_longsword' => 'xc/swords', 'example_extends' => 'xc/swords', 'example_buckler' => 'xc/shields', 'example_longbow' => 'xc/bows',
    'example_musket' => 'xc/gun', 'aod_musket' => 'xc/gun', 'aod_armor' => 'xc/custom_armor', 'debug_cannon' => 'xv/vehicle',
    'debug_multi_turret' => 'xv/vehicle', 'aod_cog' => 'xv/vehicle'];
foreach ($folders as $name => $folder) {
    $doc = new TomlDoc(file_get_contents("$dir/$name.toml"));
    $rows = $schemas->rows($schemas->forPath("plugins/$folder/$name.toml")['data'], $doc);
    $paths = array_column($rows, 'path');
    $missing = [];
    foreach ($doc->paths() as $p) {
        if ($p === 'extends' || !$doc->readable($p) || ConfigSchemas::kindOf($doc->get($p)) === 'table') {
            continue;
        }
        if (!in_array($p, $paths, true)) {
            $missing[] = $p;
        }
    }
    check("$name: every readable key has a row", $missing === [], implode(', ', array_slice($missing, 0, 6)));
    check("$name: no row twice", count($paths) === count(array_unique($paths)));
}

// ---------------------------------------------------------------- form values and edits

$text = file_get_contents("$dir/example_longsword.toml");
$rows = $schemas->rows($schemas->forPath('plugins/xc/swords/x.toml')['data'], new TomlDoc($text));
$state = [];
foreach ($rows as $i => $r) {
    $state['f' . $i] = ConfigForm::toForm($r);
}
$idx = fn (string $path) => 'f' . array_search($path, array_column($rows, 'path'), true);
$c = ConfigForm::changes($rows, $state);
check('form: untouched form changes nothing', $c['ops'] === [] && $c['errors'] === [], json_encode($c));

$edit = fn (array $set) => ConfigForm::changes($rows, array_merge($state, $set));
$c = $edit([$idx('stats.damage') => '9.5']);
check('form: a changed number is one set', count($c['ops']) === 1 && $c['ops'][0] === ['path' => 'stats.damage', 'op' => 'set', 'value' => 9.5]);
$c = $edit([$idx('stats.damage') => '10']);
check('form: a whole number in a float field stays a float', $c['ops'][0]['value'] === 10.0 && is_float($c['ops'][0]['value']));
$c = $edit([$idx('stats.durability') => '700']);
check('form: an int field stays an int', $c['ops'][0]['value'] === 700 && is_int($c['ops'][0]['value']));
$c = $edit([$idx('stats.damage') => 'lots']);
check('form: a bad number is an error and no op', $c['ops'] === [] && isset($c['errors'][$idx('stats.damage')]));
$c = $edit([$idx('stats.damage') => '']);
check('form: clearing a key in the file removes it', $c['ops'] === [['path' => 'stats.damage', 'op' => 'remove', 'value' => null]]);
$c = $edit([$idx('stats.stamina_cost') => '14']);
check('form: filling an unset key adds it, in the style the plugin uses', $c['ops'] === [['path' => 'stats.stamina_cost', 'op' => 'set', 'value' => 14]], json_encode($c['ops']));
$c = $edit([$idx('stats.unbreakable') => 'true']);
check('form: a bool set to On', $c['ops'] === [['path' => 'stats.unbreakable', 'op' => 'set', 'value' => true]]);
$c = $edit([$idx('stats.unbreakable') => '']);
check('form: a bool back to Default removes the key', $c['ops'] === [['path' => 'stats.unbreakable', 'op' => 'remove', 'value' => null]]);
$c = $edit([$idx('item.lore') => "&7First\n&7Second, with a comma"]);
check('form: a list of strings is one entry per line', $c['ops'][0]['value'] === ['&7First', '&7Second, with a comma']);

$all = ConfigForm::changes($rows, array_merge($state, [$idx('stats.damage') => '9.5', $idx('stats.stamina_cost') => '14', $idx('item.name') => '&cNew "Name"']));
$new = ConfigForm::apply($text, $all['ops']);
$back = new TomlDoc($new);
check('apply: the three edits are in the file', $back->get('stats.damage') === 9.5 && $back->get('stats.stamina_cost') === 14 && $back->get('item.name') === '&cNew "Name"');
check('apply: the comments and other lines are untouched', str_contains($new, '# Custom sword. One weapon per file') && str_contains($new, 'reach = 3.4') && str_contains($new, '# swap_delay_seconds'));
$orig = new TomlDoc($text);
$same = true;
foreach ($orig->paths() as $p) {
    if (!in_array($p, ['stats.damage', 'item.name'], true) && $back->raw($p) !== $orig->raw($p)) {
        $same = false;
    }
}
check('apply: every other value is byte-identical', $same);

// the number lists
$arr = new TomlDoc("[a]\nsize = [1.5, 2.0]\n");
$rows2 = $schemas->rows(null, $arr);
$c = ConfigForm::changes($rows2, ['f0' => '3, 4.5']);
check('form: a list of numbers', $c['ops'][0]['value'] === [3.0, 4.5] || $c['ops'][0]['value'] === [3, 4.5], json_encode($c['ops']));
$c = ConfigForm::changes($rows2, ['f0' => '3, x']);
check('form: a bad number in a list is an error', $c['ops'] === [] && isset($c['errors']['f0']));

echo $failures === 0 ? "\nAll passed\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
