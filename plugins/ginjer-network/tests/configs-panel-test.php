<?php

/**
 * The xc / xv config editor page inside a real Pelican panel, with the Wings daemon faked.
 * Run from the panel's root folder, with the plugin installed:
 *
 *   php plugins/ginjer-network/tests/configs-panel-test.php
 *
 * Creates a user, node, egg and server inside a transaction and rolls everything back.
 */

use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;
use Filament\Facades\Filament;
use Ginjer\Network\Filament\Server\Pages\Configs;
use Ginjer\Network\Services\ConfigSchemas;
use Ginjer\Network\Services\TomlDoc;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['queue.default' => 'sync', 'cache.default' => 'array']);

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " -- $detail") . "\n";
    $failures += $ok ? 0 : 1;
}

$fixtures = __DIR__ . '/fixtures/toml';
$fs = [];
$log = [];
Http::fake(function (Request $request) use (&$fs, &$log) {
    $path = (string) parse_url($request->url(), PHP_URL_PATH);
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
    $ok = fn ($body = '', $code = 200) => Http::response($body, $code, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:' . ($GLOBALS['tokenId'] ?? '') . ')']);
    if (!preg_match('#^/api/servers/([0-9a-f-]{36})(/.*)?$#', $path, $m)) {
        return $ok('', 204);
    }
    $uuid = $m[1];
    $rest = $m[2] ?? '';
    switch ($rest) {
        case '/files/list-directory':
            $dir = trim($q['directory'] ?? '/', '/');
            $out = [];
            $found = false;
            $subdirs = [];
            $log[] = 'list ' . $dir;
            foreach (array_keys($fs[$uuid] ?? []) as $file) {
                if (str_starts_with($file, $dir . '/')) {
                    $found = true;
                    $rel = substr($file, strlen($dir) + 1);
                    if (str_contains($rel, '/')) {
                        $subdirs[explode('/', $rel)[0]] = true;
                    }
                }
                if (dirname($file) === $dir) {
                    $out[] = ['name' => basename($file), 'file' => true, 'directory' => false, 'size' => strlen($fs[$uuid][$file])];
                }
            }
            foreach (array_keys($subdirs) as $d) {
                $out[] = ['name' => $d, 'file' => false, 'directory' => true, 'size' => 4096];
            }

            return $found ? $ok($out) : $ok(['error' => 'no such directory'], 404);
        case '/files/contents':
            $file = trim($q['file'], '/');

            return isset($fs[$uuid][$file]) ? $ok($fs[$uuid][$file]) : $ok(['error' => 'not found'], 404);
        case '/files/write':
            $fs[$uuid][trim($q['file'], '/')] = $request->body();
            $log[] = 'write ' . trim($q['file'], '/');

            return $ok('', 204);
        case '/commands':
            $log[] = 'command ' . implode(' + ', $request->data()['commands']);

            return $ok('', 204);
    }

    return $ok('', 204);
});

DB::beginTransaction();
try {
    $user = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'cfg_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    $user->syncRoles(Role::getRootAdmin());
    $stranger = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'str_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    $node = Node::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'public' => true, 'name' => 'cfg-node', 'fqdn' => 'wings.test', 'scheme' => 'http',
        'behind_proxy' => false, 'memory' => 65536, 'memory_overallocate' => 0, 'disk' => 500000, 'disk_overallocate' => 0, 'cpu' => 0, 'cpu_overallocate' => 0,
        'upload_size' => 100, 'daemon_token_id' => Str::random(Node::DAEMON_TOKEN_ID_LENGTH), 'daemon_token' => Str::random(Node::DAEMON_TOKEN_LENGTH),
        'daemon_listen' => 8080, 'daemon_connect' => 8080, 'daemon_sftp' => 2022, 'daemon_base' => '/var/lib/pelican/volumes', 'maintenance_mode' => false]);
    $GLOBALS['tokenId'] = $node->daemon_token_id;
    $egg = Egg::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'author' => 'test@example.com', 'docker_images' => ['a' => 'a'], 'config_logs' => '{}',
        'config_startup' => '{}', 'config_stop' => '{}', 'config_files' => '{}', 'name' => 'cfg-egg', 'description' => 'test', 'startup_commands' => ['Default' => 'java -jar server.jar']]);
    $a = Allocation::forceCreate(['ip' => '10.3.0.1', 'port' => 25999, 'node_id' => $node->id]);
    $server = Server::forceCreate(['owner_id' => $user->id, 'node_id' => $node->id, 'allocation_id' => $a->id, 'egg_id' => $egg->id,
        'uuid' => Uuid::uuid4()->toString(), 'uuid_short' => Str::lower(Str::random(8)), 'name' => 'cfg', 'description' => '',
        'skip_scripts' => 0, 'status' => null, 'memory' => 4096, 'swap' => 0, 'disk' => 10000, 'io' => 500, 'cpu' => 0,
        'oom_killer' => false, 'startup' => 'java -jar server.jar', 'image' => 'x', 'backup_limit' => 10]);
    $a->forceFill(['server_id' => $server->id])->save();

    $sword = file_get_contents("$fixtures/example_longsword.toml");
    $fs[$server->uuid] = [
        'server.properties' => 'motd=hi',
        'plugins/xc/swords/example_longsword.toml' => $sword,
        'plugins/xc/swords/presets/one_handed.toml' => "[stats]\ndamage = 7.0\n",
        'plugins/xc/gun/example_musket.toml' => file_get_contents("$fixtures/example_musket.toml"),
        'plugins/xc/config.toml' => "[anticheat]\nenabled = true\n",
        'plugins/xv/vehicle/debug_multi_turret.toml' => file_get_contents("$fixtures/debug_multi_turret.toml"),
        'plugins/xc/swords/readme.txt' => 'not toml',
    ];
    $uuid = $server->uuid;

    auth()->login($user);
    Filament::setCurrentPanel(Filament::getPanel('server'));
    Filament::setTenant($server);

    check('the page is reachable by the owner', Configs::canAccess());
    auth()->login($stranger);
    check('and not by somebody without file access', !Configs::canAccess());
    auth()->login($user);

    // a subuser with file access but no console
    $fileOnly = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'fo_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    Subuser::forceCreate(['user_id' => $fileOnly->id, 'server_id' => $server->id, 'permissions' => ['file.update', 'file.read', 'file.read-content']]);
    $withConsole = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'wc_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    Subuser::forceCreate(['user_id' => $withConsole->id, 'server_id' => $server->id, 'permissions' => ['file.update', 'control.console']]);

    $server->load('subusers'); // the permission checks above cached it empty
    $page = Livewire::actingAs($user)->test(Configs::class);
    $listCalls = array_values(array_filter($log, fn ($l) => str_starts_with($l, 'list ')));
    check('opening the page lists only the folders that exist', count($listCalls) <= 8, count($listCalls) . ' calls: ' . implode(', ', $listCalls));
    $log = [];
    $options = $page->get('options');
    check('lists the config folders that exist', isset($options['xc sword']['plugins/xc/swords/example_longsword.toml']) && isset($options['xc gun']['plugins/xc/gun/example_musket.toml'])
        && isset($options['xv vehicle']['plugins/xv/vehicle/debug_multi_turret.toml']) && isset($options['xc config.toml']['plugins/xc/config.toml']), json_encode(array_map('array_keys', $options)));
    check('lists presets', isset($options['xc sword presets']['plugins/xc/swords/presets/one_handed.toml']));
    check('skips other files', !str_contains(json_encode($options), 'readme.txt') && !str_contains(json_encode($options), 'server.properties'));

    // ---- open a file
    $path = 'plugins/xc/swords/example_longsword.toml';
    $page->set('file', $path);
    check('opening a file loads its text', $page->get('loaded') === $sword && $page->get('error') === null, (string) $page->get('error'));
    check('a file never saved here has nothing to undo', $page->get('hasBackup') === false);
    $schemas = app(ConfigSchemas::class);
    $rows = $schemas->rows($schemas->forPath($path)['data'], new TomlDoc($sword));
    $field = fn (string $p) => 'f' . array_search($p, array_column($rows, 'path'), true);
    $data = $page->get('data');
    check('the form is filled from the file', ($data[$field('stats.damage')] ?? null) === '8.0' && ($data[$field('item.name')] ?? null) === '&fLongsword', json_encode(array_slice($data, 0, 5)));
    $html = $page->html();
    check('the options are on the page with their descriptions', str_contains($html, 'data-path="stats.damage"') && str_contains($html, 'stamina per swing'));

    // ---- save a change
    $other = $fs[$uuid][$path]; // somebody else edits another key while the form is open
    $fs[$uuid][$path] = str_replace('reach = 3.4', 'reach = 3.9', $other);
    $other_after = $fs[$uuid][$path];
    $page->set('data.' . $field('stats.damage'), '9.5')->set('data.' . $field('stats.stamina_cost'), '14')->call('save');
    $saved = $fs[$uuid][$path];
    $doc = new TomlDoc($saved);
    check('save writes the changed keys', $doc->get('stats.damage') === 9.5 && $doc->get('stats.stamina_cost') === 14, $saved);
    check('save keeps what somebody else changed meanwhile', $doc->get('stats.reach') === 3.9);
    check('save keeps the comments', str_contains($saved, '# Custom sword. One weapon per file') && str_contains($saved, '# swap_delay_seconds'));
    check('the file as it was is kept as a backup first, then the file is written', $log === ['write ' . $path . '.bak', 'write ' . $path], json_encode($log));
    check('the backup is the text from before the save', ($fs[$uuid][$path . '.bak'] ?? null) === $other_after, (string) ($fs[$uuid][$path . '.bak'] ?? 'none'));
    check('and the page knows there is something to undo', $page->get('hasBackup') === true);
    check('the saved text is the new baseline', $page->get('loaded') === $saved);
    check('the form shows the saved values', ($page->get('data')[$field('stats.damage')] ?? null) === '9.5');

    // ---- nothing changed
    $before = $fs[$uuid][$path];
    $page->call('save');
    check('saving without changes writes nothing', $fs[$uuid][$path] === $before && count($log) === 2);

    // ---- a bad number
    $rows2 = $schemas->rows($schemas->forPath($path)['data'], new TomlDoc($saved));
    $f2 = fn (string $p) => 'f' . array_search($p, array_column($rows2, 'path'), true);
    $page->set('data.' . $f2('stats.damage'), 'lots')->call('save');
    check('a bad number saves nothing', $fs[$uuid][$path] === $before && count($log) === 2);

    // ---- clearing a key removes it
    $page->set('data.' . $f2('stats.damage'), '9.5')->set('data.' . $f2('stats.stamina_cost'), '')->call('save');
    check('clearing a key removes it from the file', !(new TomlDoc($fs[$uuid][$path]))->has('stats.stamina_cost') && (new TomlDoc($fs[$uuid][$path]))->get('stats.damage') === 9.5);

    // ---- undo the last save
    $now = $fs[$uuid][$path];
    $bak = $fs[$uuid][$path . '.bak'];
    check('the backup differs from the file', $bak !== $now);
    $page->call('undo');
    check('undo puts the earlier text back', $fs[$uuid][$path] === $bak);
    check('the undone text becomes the backup, so a second undo redoes it', $fs[$uuid][$path . '.bak'] === $now);
    check('the page shows the restored file', $page->get('loaded') === $bak && $page->get('error') === null);
    $page->call('undo');
    check('undo twice is a redo', $fs[$uuid][$path] === $now && $fs[$uuid][$path . '.bak'] === $bak);
    $page->call('refreshList');
    check('backups are not listed as config files', !str_contains(json_encode($page->get('options')), '.bak'));

    // ---- other kinds of files
    $page->set('file', 'plugins/xc/gun/example_musket.toml');
    check('a gun file opens', $page->get('error') === null && str_contains($page->get('loaded'), '[sound]'));
    $page->set('file', 'plugins/xv/vehicle/debug_multi_turret.toml');
    $veh = $page->html();
    check('a vehicle file with [[element]] tables opens, without showing the table items', $page->get('error') === null && str_contains($veh, 'data-path="name"') && !str_contains($veh, 'data-path="element.'), (string) $page->get('error'));
    $page->set('file', 'plugins/xc/swords/presets/one_handed.toml');
    check('a preset opens', $page->get('error') === null);

    // ---- paths outside xc/xv are refused
    $writes = count($log);
    foreach (['server.properties', 'plugins/xc/../../server.properties', 'plugins/other/a.toml', '/etc/passwd', 'plugins/xc/swords/readme.txt', $path . '.bak'] as $bad) {
        $page->set('file', $bad);
        check("refuses $bad", $page->get('error') !== null && $page->get('loaded') === '', (string) $page->get('error'));
    }
    check('and wrote nothing', count($log) === $writes);

    // ---- reload
    $page->set('file', $path)->call('reload');
    check('reload sends /xc reload and /xv reload', end($log) === 'command xc reload + xv reload', json_encode(array_slice($log, -2)));

    // ---- reload needs the console permission, not only file access
    $commands = function () use (&$log) {
        return count(array_filter($log, fn ($l) => str_starts_with($l, 'command ')));
    };
    $before = $commands();
    auth()->login($fileOnly);
    check('a subuser with file access can open the page', Configs::canAccess());
    Livewire::actingAs($fileOnly)->test(Configs::class)->call('reload');
    check('but cannot reload without the console permission', $commands() === $before, json_encode(array_slice($log, -3)));
    auth()->login($withConsole);
    Livewire::actingAs($withConsole)->test(Configs::class)->call('reload');
    check('with the console permission they can', $commands() === $before + 1 && end($log) === 'command xc reload + xv reload');
    auth()->login($user);
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "\nAll passed\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
