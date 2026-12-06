<?php

/**
 * End-to-end checks for the network operations (plugins on every shard, rolling updates, health,
 * network backups) inside a real panel, against a fake Wings that keeps state: power actions
 * change a server's state, and files can be listed, uploaded, renamed and deleted.
 *
 *   cd <panel> && php plugins/ginjer-network/tests/ops-panel-test.php
 *
 * Runs in a database transaction that is rolled back at the end.
 */

use App\Models\Allocation;
use App\Models\Backup;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Jobs\RollingUpdate;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkBackup;
use Ginjer\Network\Models\NetworkMember;
use Ginjer\Network\Services\Health\NetworkHealth;
use Ginjer\Network\Services\NetworkPlugins;
use Ginjer\Network\Services\Ops\Busy;
use Ginjer\Network\Services\Ops\NetworkBackups;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['queue.default' => 'sync', 'cache.default' => 'array', 'backups.throttles.limit' => 100]); // the test takes several backups in a row
ServerLifecycle::$sleep = fn (int $s) => null; // never really wait

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " -- $detail") . "\n";
    $failures += $ok ? 0 : 1;
}

// ---------------- a fake Wings with state
$fs = [];      // uuid => [path => content]
$state = [];   // uuid => running|offline
$log = [];     // what happened, in order: "power west stop", "upload west plugins/nodes-0.1.jar.ginjer-new", ...
$names = [];   // uuid => short name for the log
$failUpload = false;
$neverStarts = []; // uuids that don't come back up
Http::fake(function (Request $request) use (&$fs, &$state, &$log, &$names, &$failUpload, &$neverStarts) {
    $url = $request->url();
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $ok = fn ($body = '', $code = 200) => Http::response($body, $code, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:' . ($GLOBALS['tokenId'] ?? '') . ')']);

    // downloads from GitHub
    if (str_contains($url, 'github.com/ginjerul/reef/releases/download/dev-main/reef.jar')) {
        return Http::response('NEW-REEF', 200);
    }
    if (str_starts_with($url, 'https://api.github.com/repos/ginjerul/ginjer-nodes/releases/tags/dev-master')) {
        if (($request->header('Authorization')[0] ?? '') !== 'Bearer ghp_test') {
            return Http::response(['message' => 'Not Found'], 404);
        }

        return Http::response(['assets' => [
            ['name' => 'nodes.jar', 'url' => 'https://api.github.com/repos/ginjerul/ginjer-nodes/releases/assets/1'],
            ['name' => 'ginjermap.jar', 'url' => 'https://api.github.com/repos/ginjerul/ginjer-nodes/releases/assets/2'],
        ]], 200);
    }
    if (str_starts_with($url, 'https://api.github.com/repos/ginjerul/ginjer-nodes/releases/assets/')) {
        return Http::response(str_ends_with($url, '/1') ? 'NEW-NODES' : 'NEW-MAP', 200);
    }

    // Discord
    if (str_starts_with($url, 'https://discord.com/api/webhooks/')) {
        $log[] = 'discord ' . ($request->data()['embeds'][0]['title'] ?? '');

        return Http::response('', 204);
    }
    // Modrinth search and a project's versions, by loader and Minecraft version (the network installer)
    if (str_starts_with($url, 'https://api.modrinth.com/v2/search')) {
        return Http::response(['hits' => [
            ['slug' => 'coolplug', 'title' => 'CoolPlug', 'description' => 'Does cool things', 'downloads' => 12345, 'author' => 'someone', 'categories' => ['paper', 'velocity']],
            ['slug' => 'bad slug!', 'title' => 'Broken', 'description' => '', 'downloads' => 1, 'author' => 'x', 'categories' => ['paper']],
        ]], 200);
    }
    if (str_starts_with($url, 'https://api.modrinth.com/v2/project/coolplug/version')) {
        $loaders = json_decode($q['loaders'] ?? '[]', true);
        $games = json_decode($q['game_versions'] ?? '[]', true);
        if ($games === ['1.8']) {
            return Http::response([], 200);
        }
        $velocity = $loaders === ['velocity'];

        return Http::response([['version_number' => '2.0', 'files' => [['primary' => true, 'filename' => $velocity ? 'CoolPlug-Velocity-2.0.jar' : 'CoolPlug-2.0.jar', 'url' => 'https://cdn.modrinth.com/data/coolplug/versions/v2/' . ($velocity ? 'CoolPlug-Velocity-2.0.jar' : 'CoolPlug-2.0.jar')]]]], 200);
    }
    // Modrinth by file hash (plugin updates)
    if ($url === 'https://api.modrinth.com/v2/version_files' || $url === 'https://api.modrinth.com/v2/version_files/update') {
        $known = $GLOBALS['coolSha'] ?? '';
        if (!in_array($known, $request->data()['hashes'] ?? [], true)) {
            return Http::response([], 200);
        }

        return Http::response(str_ends_with($url, '/update')
            ? [$known => ['id' => 'v2', 'project_id' => 'cool', 'version_number' => '1.1', 'files' => [['primary' => true, 'url' => 'https://cdn.modrinth.com/data/cool/versions/v2/Cool-1.1.jar', 'filename' => 'Cool-1.1.jar']]]]
            : [$known => ['id' => 'v1', 'project_id' => 'cool', 'version_number' => '1.0']], 200);
    }
    if ($url === 'https://cdn.modrinth.com/data/cool/versions/v2/Cool-1.1.jar') {
        return Http::response('COOL-1.1', 200);
    }
    // Modrinth
    if (str_starts_with($url, 'https://api.modrinth.com/v2/project/chunky/version')) {
        return Http::response(($q['loaders'] ?? '') === '["paper"]' ? [
            ['version_number' => '1.4.40', 'files' => [['primary' => true, 'filename' => 'Chunky-Bukkit-1.4.40.jar', 'url' => 'https://cdn.modrinth.com/data/fALzjamp/versions/x/Chunky-Bukkit-1.4.40.jar']]],
            ['version_number' => '1.4.36', 'files' => [['primary' => true, 'filename' => 'Chunky-Bukkit-1.4.36.jar', 'url' => 'https://cdn.modrinth.com/old.jar']]],
        ] : [], 200);
    }

    // Wings
    if ($path === '/upload/file') {
        if ($failUpload) {
            return $ok(['error' => 'disk full'], 500);
        }
        $claims = json_decode(base64_decode(strtr(explode('.', $q['token'])[1], '-_', '+/')), true);
        $uuid = $claims['server_uuid'];
        preg_match('/filename="([^"]+)"/', $request->body(), $m);
        $body = $request->body();
        $content = trim(substr($body, strpos($body, "\r\n\r\n") + 4, strrpos($body, "\r\n--") - strpos($body, "\r\n\r\n") - 4));
        $file = trim(($q['directory'] ?? '/') . '/' . $m[1], '/');
        $fs[$uuid][$file] = $content;
        $log[] = "upload {$names[$uuid]} $file";

        return $ok('', 200);
    }
    if (!preg_match('#^/api/servers/([0-9a-f-]{36})(/.*)?$#', $path, $m)) {
        return $ok('', 204);
    }
    $uuid = $m[1];
    $rest = $m[2] ?? '';
    $names[$uuid] ??= 'new-' . substr($uuid, 0, 4); // servers the code under test created
    $data = $request->data();
    switch (true) {
        case $rest === '' && $request->method() === 'GET':
            return $ok(['state' => $state[$uuid] ?? 'offline', 'utilization' => ['memory_bytes' => 3 * 1073741824, 'memory_limit_bytes' => 8 * 1073741824, 'cpu_absolute' => 87.5, 'uptime' => 3600000]]);
        case $rest === '/power':
            $log[] = "power {$names[$uuid]} {$data['action']}";
            $state[$uuid] = in_array($data['action'], ['start', 'restart'], true) && !in_array($uuid, $neverStarts, true) ? 'running' : 'offline';

            return $ok('', 204);
        case $rest === '/commands':
            if (($state[$uuid] ?? 'offline') !== 'running') {
                return $ok(['errors' => [['detail' => 'Server must be online in order to send commands.']]], 502);
            }
            $log[] = "command {$names[$uuid]} " . implode(' + ', $data['commands']);
            if (str_contains(implode(' ', $data['commands']), 'spark profiler start') && ($GLOBALS['sparkRunning'] ?? false)) {
                $fs[$uuid]['logs/latest.log'] = ($fs[$uuid]['logs/latest.log'] ?? '') . "[18:40:01 INFO]: [⚡] Profiler is already running!\n";
            } elseif (str_contains(implode(' ', $data['commands']), 'spark profiler start') && str_contains(implode(' ', $data['commands']), '--save-to-file') && !($GLOBALS['sparkWritesNothing'] ?? false)) {
                // spark writes its profile when the timeout is over
                $fs[$uuid]['plugins/spark/profile-2026-12-06_18.40.00.sparkprofile'] = file_get_contents(__DIR__ . '/fixtures/spark-sample.sparkprofile');
            }

            return $ok('', 204);
        case $rest === '/files/compress':
            $archive = $data['name'] . '.tar.gz';
            $fs[$uuid][$archive] = 'ARCHIVE:' . $uuid;
            $log[] = "compress {$names[$uuid]} " . implode(',', $data['files']);

            return $ok(['name' => $archive]);
        case $rest === '/files/decompress':
            $archive = trim($data['root'] . '/' . $data['file'], '/');
            $from = $GLOBALS['archives'][$archive] ?? null;
            foreach ($from ? $fs[$from] : [] as $file => $content) {
                if (!str_starts_with($file, 'logs/') && !str_ends_with($file, '.tar.gz')) {
                    $fs[$uuid][$file] = $content;
                }
            }
            $log[] = "decompress {$names[$uuid]} $archive";

            return $ok('', 204);
        case $rest === '/files/list-directory':
            $dir = trim($q['directory'] ?? '/', '/');
            $out = [];
            $folders = [];
            foreach (array_keys($fs[$uuid] ?? []) as $file) {
                if (dirname($file) === ($dir === '' ? '.' : $dir)) {
                    $out[] = ['name' => basename($file), 'file' => true, 'directory' => false, 'size' => strlen($fs[$uuid][$file])]
                        + (isset($GLOBALS['mtimes']["$uuid:$file"]) ? ['modified' => $GLOBALS['mtimes']["$uuid:$file"]] : []);
                } elseif (str_starts_with($file, $dir === '' ? '' : "$dir/")) {
                    $folders[explode('/', substr($file, $dir === '' ? 0 : strlen($dir) + 1))[0]] = true;
                }
            }
            foreach (array_keys($folders) as $folder) {
                $out[] = ['name' => $folder, 'file' => false, 'directory' => true, 'size' => 4096];
            }

            return $ok($out);
        case $rest === '/files/write':
            $file = trim($q['file'], '/');
            $fs[$uuid][$file] = $request->body();
            $log[] = "write {$names[$uuid]} $file";

            return $ok('', 204);
        case $rest === '/files/contents':
            $file = trim($q['file'], '/');

            return isset($fs[$uuid][$file]) ? $ok($fs[$uuid][$file]) : $ok(['error' => 'not found'], 404);
        case $rest === '/files/pull':
            $fs[$uuid][trim(trim($data['root'], '/') . '/' . $data['file_name'], '/')] = 'downloaded from ' . $data['url'];
            if (str_contains($data['url'], '/download/file?token=')) {
                // a signed link to another server's archive: remember whose files it holds
                $claims = json_decode(base64_decode(strtr(explode('.', explode('token=', $data['url'])[1])[1], '-_', '+/')), true);
                $GLOBALS['archives'][$data['file_name']] = $claims['server_uuid'];
            }
            $log[] = "pull {$names[$uuid]} {$data['url']}";

            return $ok('', 204);
        case $rest === '/files/rename':
            foreach ($data['files'] as $r) {
                $from = trim($data['root'] . '/' . $r['from'], '/');
                $to = trim($data['root'] . '/' . $r['to'], '/');
                if (array_key_exists($from, $fs[$uuid])) {
                    $fs[$uuid][$to] = $fs[$uuid][$from];
                    unset($fs[$uuid][$from]);
                }
                foreach (array_keys($fs[$uuid]) as $key) { // a folder: everything inside it moves
                    if (str_starts_with($key, "$from/")) {
                        $fs[$uuid][$to . substr($key, strlen($from))] = $fs[$uuid][$key];
                        unset($fs[$uuid][$key]);
                    }
                }
                $log[] = "rename {$names[$uuid]} $from -> $to";
            }

            return $ok('', 204);
        case $rest === '/files/delete':
            foreach ($data['files'] as $f) {
                $path = trim($data['root'] . '/' . $f, '/');
                unset($fs[$uuid][$path]);
                foreach (array_keys($fs[$uuid]) as $key) { // a folder: everything inside it
                    if (str_starts_with($key, "$path/")) {
                        unset($fs[$uuid][$key]);
                    }
                }
                $log[] = "delete {$names[$uuid]} $path";
            }

            return $ok('', 204);
        case $rest === '/backup':
            $log[] = "backup {$names[$uuid]}";

            return $ok('', 204);
        case str_ends_with($rest, '/restore'):
            $log[] = "restore {$names[$uuid]} truncate=" . var_export($data['truncate_directory'], true);

            return $ok('', 204);
        case $rest === '/sync':
            return $ok('', 204);
    }

    return $ok('', 204);
});

DB::beginTransaction();
try {
    $user = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'ops_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    $user->syncRoles(Role::getRootAdmin());
    $node = Node::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'public' => true, 'name' => 'ops-node', 'fqdn' => 'wings.test', 'scheme' => 'http',
        'behind_proxy' => false, 'memory' => 65536, 'memory_overallocate' => 0, 'disk' => 500000, 'disk_overallocate' => 0, 'cpu' => 0, 'cpu_overallocate' => 0,
        'upload_size' => 100, 'daemon_token_id' => Str::random(Node::DAEMON_TOKEN_ID_LENGTH), 'daemon_token' => Str::random(Node::DAEMON_TOKEN_LENGTH),
        'daemon_listen' => 8080, 'daemon_connect' => 8080, 'daemon_sftp' => 2022, 'daemon_base' => '/var/lib/pelican/volumes', 'maintenance_mode' => false]);
    $GLOBALS['tokenId'] = $node->daemon_token_id;
    $egg = Egg::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'author' => 'test@example.com', 'docker_images' => ['a' => 'a'], 'config_logs' => '{}',
        'config_startup' => '{}', 'config_stop' => '{}', 'config_files' => '{}', 'name' => 'ops-egg', 'description' => 'test', 'startup_commands' => ['Default' => 'java -jar server.jar']]);

    $make = function (string $name, int $port, string $initial) use ($user, $node, $egg, &$state, &$names, &$fs): Server {
        $a = Allocation::forceCreate(['ip' => '10.2.0.1', 'port' => $port, 'node_id' => $node->id]);
        $s = Server::forceCreate(['owner_id' => $user->id, 'node_id' => $node->id, 'allocation_id' => $a->id, 'egg_id' => $egg->id,
            'uuid' => Uuid::uuid4()->toString(), 'uuid_short' => Str::lower(Str::random(8)), 'name' => $name, 'description' => '',
            'skip_scripts' => 0, 'status' => null, 'memory' => 4096, 'swap' => 0, 'disk' => 10000, 'io' => 500, 'cpu' => 0,
            'oom_killer' => false, 'startup' => 'java -jar server.jar', 'image' => 'x', 'backup_limit' => 10]);
        $a->forceFill(['server_id' => $s->id])->save();
        $state[$s->uuid] = $initial;
        $names[$s->uuid] = $name;
        $fs[$s->uuid] = [];

        return $s;
    };
    $redis = $make('redis', 26379, 'running');
    $west = $make('west', 25565, 'running');   // leader
    $east = $make('east', 25566, 'running');
    $north = $make('north', 25567, 'offline'); // a shard that's off
    $proxy = $make('proxy', 25577, 'running');
    foreach ([$west, $east, $north] as $s) {
        $fs[$s->uuid] = ['server.jar' => 'OLD-REEF', 'plugins/nodes-0.1.1.jar' => 'OLD-NODES', 'plugins/ginjermap-0.1.1.jar' => 'OLD-MAP', 'plugins/Essentials.jar' => 'E', 'plugins/spark.jar' => 'S'];
    }
    $fs[$east->uuid]['plugins/spark.jar.disabled'] = $fs[$east->uuid]['plugins/spark.jar'];
    unset($fs[$east->uuid]['plugins/spark.jar']);

    $network = Network::create(['name' => 'ops-net', 'world' => 'world', 'regions' => '', 'backup_before_risky' => false /* tested on its own below */, 'redis_host' => '127.0.0.1', 'redis_port' => 1, 'key_prefix' => 'nodes',
        'nodes_repo' => 'ginjerul/ginjer-nodes', 'nodes_release' => 'dev-master', 'github_token' => 'ghp_test', 'restart_settle_seconds' => 0, 'lag_tps' => 15, 'lag_minutes' => 3]);
    foreach ([[$redis, MemberRole::Redis, null, false], [$west, MemberRole::Shard, 'west', true], [$east, MemberRole::Shard, 'east', false],
        [$north, MemberRole::Shard, 'north', false], [$proxy, MemberRole::Proxy, null, false]] as [$s, $role, $shard, $leader]) {
        NetworkMember::create(['network_id' => $network->id, 'server_id' => $s->id, 'role' => $role, 'shard_name' => $shard, 'nodes_leader' => $leader]);
    }
    $network->refresh();

    // ---------------- plugins on every shard
    $plugins = collect(app(NetworkPlugins::class)->list($network)['plugins'])->keyBy('file');
    check('plugins: one row per plugin across shards', $plugins->count() === 4, $plugins->keys()->toJson());
    check('plugins: a plugin off on one shard shows as mixed', $plugins['spark.jar']['mixed'] && $plugins['spark.jar']['on'] === 2 && $plugins['spark.jar']['off'] === 1);
    $r = app(NetworkPlugins::class)->set($network, 'spark.jar', false);
    check('plugins: switching off changes only the shards that had it on', $r['changed'] === 2 && $r['failed'] === []);
    check('plugins: now off everywhere', collect([$west, $east, $north])->every(fn ($s) => isset($fs[$s->uuid]['plugins/spark.jar.disabled']) && !isset($fs[$s->uuid]['plugins/spark.jar'])));
    check('plugins: proxy and Redis untouched', !collect($log)->contains(fn ($l) => str_contains($l, ' proxy ') || str_contains($l, ' redis ')));

    // ---------------- rolling update
    $log = [];
    app()->call([new RollingUpdate($network->id, ['reef' => true, 'nodes' => true, 'ginjermap' => true], $user->id), 'handle']);
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->latest()->value('data');
    check('update: finished', str_contains((string) $note, 'Rolling update of ops-net finished'), (string) $note);
    $uploads = collect($log)->filter(fn ($l) => str_starts_with($l, 'upload'))->values();
    check('update: 3 files uploaded to each of 3 shards under a temporary name', $uploads->count() === 9 && $uploads->every(fn ($l) => str_ends_with($l, '.ginjer-new')), $uploads->toJson());
    $firstPower = collect($log)->search(fn ($l) => str_starts_with($l, 'power'));
    $lastUpload = $uploads->isEmpty() ? -1 : collect($log)->search($uploads->last());
    check('update: every upload finishes before any shard is restarted', $firstPower > $lastUpload);
    $powers = collect($log)->filter(fn ($l) => str_starts_with($l, 'power'))->values()->all();
    check('update: one shard at a time, followers first, leader last; the offline shard isn\'t started',
        $powers === ['power east stop', 'power east start', 'power west stop', 'power west start'], json_encode($powers));
    $eastStop = array_search('power east stop', $log);
    $eastSwap = array_search('rename east server.jar.ginjer-new -> server.jar', $log);
    $eastStart = array_search('power east start', $log);
    check('update: files swapped while the shard is stopped', $eastStop < $eastSwap && $eastSwap < $eastStart, json_encode($log));
    check('update: new files in place, names kept', collect([$west, $east, $north])->every(fn ($s) => ($fs[$s->uuid]['server.jar'] ?? '') === 'NEW-REEF'
        && ($fs[$s->uuid]['plugins/nodes-0.1.1.jar'] ?? '') === 'NEW-NODES' && ($fs[$s->uuid]['plugins/ginjermap-0.1.1.jar'] ?? '') === 'NEW-MAP'
        && !collect(array_keys($fs[$s->uuid]))->contains(fn ($f) => str_ends_with($f, '.ginjer-new'))));
    check('update: the offline shard got the files and stays offline', $state[$north->uuid] === 'offline' && $fs[$north->uuid]['server.jar'] === 'NEW-REEF');
    check('update: not busy afterwards', !Busy::is($network->id));

    // a failing upload restarts nothing
    $log = [];
    $failUpload = true;
    app()->call([new RollingUpdate($network->id, ['reef' => true], $user->id), 'handle']);
    $failUpload = false;
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->orderByDesc('created_at')->get()->pluck('data')->first(fn ($d) => str_contains($d, 'stopped'));
    check('update: a failed upload stops it before any restart', !collect($log)->contains(fn ($l) => str_starts_with($l, 'power')) && $note !== null, json_encode($log));

    // a private repository without a token is explained
    $network->update(['github_token' => null]);
    app()->call([new RollingUpdate($network->id, ['nodes' => true], $user->id), 'handle']);
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->first(fn ($d) => str_contains($d, 'needs a GitHub token'));
    check('update: a missing token for a private repo is explained', $note !== null);
    $network->update(['github_token' => 'ghp_test']);

    // plain rolling restart
    $log = [];
    app()->call([new RollingUpdate($network->id, [], $user->id), 'handle']);
    check('rolling restart: restarts running shards in order, uploads nothing',
        collect($log)->filter(fn ($l) => str_starts_with($l, 'power'))->values()->all() === ['power east stop', 'power east start', 'power west stop', 'power west start']
        && !collect($log)->contains(fn ($l) => str_starts_with($l, 'upload')));

    // configured rolling restarts: leader first, 2 at a time, a warning, the proxy too
    $network->update(['rolling_order' => 'leader_first', 'rolling_batch' => 2, 'rolling_warn_seconds' => 30, 'rolling_include_proxy' => true]);
    $log = [];
    app()->call([new RollingUpdate($network->id, [], $user->id), 'handle']);
    $steps = collect($log)->filter(fn ($l) => str_starts_with($l, 'power') || str_starts_with($l, 'command'))->values()->all();
    check('configured: leader first, then the followers together, then the proxy; each warned first', $steps === [
        'command west say This area restarts in 30 seconds. You can rejoin right after.', 'power west stop', 'power west start',
        'command east say This area restarts in 30 seconds. You can rejoin right after.', 'power east stop', 'power east start',
        'command proxy say This area restarts in 30 seconds. You can rejoin right after.', 'power proxy stop', 'power proxy start',
    ], json_encode($steps));
    check('configured: the offline shard isn\'t warned or started', !collect($log)->contains(fn ($l) => str_contains($l, ' north ')));

    // a shard that doesn't come back
    $network->update(['rolling_order' => 'followers_first', 'rolling_batch' => 1, 'rolling_warn_seconds' => 0, 'rolling_include_proxy' => false, 'rolling_on_failure' => 'stop']);
    $neverStarts = [$east->uuid];
    $log = [];
    app()->call([new RollingUpdate($network->id, [], $user->id), 'handle']);
    check('on failure "stop": nothing after the failed shard is touched', !collect($log)->contains(fn ($l) => str_contains($l, 'power west')), json_encode($log));
    $network->update(['rolling_on_failure' => 'continue']);
    $state[$east->uuid] = 'running';
    $log = [];
    app()->call([new RollingUpdate($network->id, [], $user->id), 'handle']);
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->last();
    check('on failure "continue": the rest still restart', in_array('power west start', $log, true), json_encode($log));
    check('on failure "continue": the problem is reported', str_contains((string) $note, 'with problems') && str_contains((string) $note, 'east didn'), (string) $note);
    $neverStarts = [];
    $state[$east->uuid] = 'running';
    $network->update(['rolling_on_failure' => 'stop']);

    // ---------------- health
    $health = app(NetworkHealth::class);
    $shards = $health->shards($network);
    check('health: Wings resources per shard', $shards['west']['memory_mb'] === 3072 && $shards['west']['memory_limit_mb'] === 8192 && $shards['west']['cpu'] === 87.5);
    check('health: Redis down means not reporting', $shards['west']['reporting'] === false);
    $before = DB::table('notifications')->where('notifiable_id', $user->id)->count();
    $network->update(['discord_webhook' => 'https://discord.com/api/webhooks/123/abc-DEF', 'discord_level' => 'alerts']);
    $fs[$east->uuid]['logs/latest.log'] = "[10:00:00 INFO]: Done\n[10:04:00 ERROR]: Could not pass event BlockBreakEvent to Essentials v2.20\njava.lang.IllegalStateException: broken\n";
    $health->check($network);       // remembers everything as running
    $state[$east->uuid] = 'offline';
    $log = [];
    $health->check($network);       // east went down
    $alerts = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->slice($before);
    check('health: root admins are told a shard went down', $alerts->contains(fn ($d) => str_contains($d, 'ops-net: east is down')), $alerts->toJson());
    $events = \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->get();
    check('activity: the alert is in the network\'s activity log', $events->contains(fn ($e) => $e->kind === 'health.down' && $e->title === 'east is down' && $e->level === 'danger' && $e->user_id === null));
    $crash = $events->firstWhere('kind', 'crash');
    check('crash detective: says why east went down and which plugin', $crash !== null && str_contains($crash->title, 'east went down: Essentials threw an error while handling BlockBreakEvent')
        && str_contains((string) $crash->body, 'IllegalStateException'), (string) $crash?->title);
    check('crash detective: root admins get it too', DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->contains(fn ($d) => str_contains($d, 'Essentials threw an error')));
    check('discord: alerts are posted', in_array('discord east is down', $log, true) && collect($log)->contains(fn ($l) => str_starts_with($l, 'discord east went down: Essentials')), json_encode($log));
    $log = [];
    \Ginjer\Network\Services\Activity\NetworkLog::record($network, 'power', 'Start network (5 servers)');
    check('discord: plain actions aren\'t posted when it\'s set to alerts', !collect($log)->contains(fn ($l) => str_starts_with($l, 'discord')));
    $network->update(['discord_level' => 'all']);
    \Ginjer\Network\Services\Activity\NetworkLog::record($network, 'power', 'Stop network (5 servers)', null, 'info', $user->id);
    check('discord: everything when set to all', in_array('discord Stop network (5 servers)', $log, true));
    $payload = \Ginjer\Network\Jobs\PostToDiscord::payload('ops-net', 'x', 'y', 'danger', 'admin');
    check('discord: never pings anyone', $payload['allowed_mentions'] === ['parse' => []] && $payload['embeds'][0]['color'] === 0xEF4444 && $payload['embeds'][0]['footer']['text'] === 'ops-net · by admin');
    check('discord: only Discord webhook links', \Ginjer\Network\Services\Activity\NetworkLog::validWebhook('https://discord.com/api/webhooks/1/x_Y-z') && !\Ginjer\Network\Services\Activity\NetworkLog::validWebhook('https://evil.example/api/webhooks/1/x'));
    $network->update(['discord_webhook' => null]);
    unset($fs[$east->uuid]['logs/latest.log']);
    Busy::start($network->id);
    $state[$west->uuid] = 'offline';
    $count = DB::table('notifications')->where('notifiable_id', $user->id)->count();
    $health->check($network);
    check('health: quiet while the network is busy', DB::table('notifications')->where('notifiable_id', $user->id)->count() === $count);
    $metrics = \Ginjer\Network\Models\ShardMetric::where('network_id', $network->id)->get();
    check('history: every check stores one row per shard', $metrics->count() === 9 && $metrics->pluck('shard')->unique()->sort()->values()->all() === ['east', 'north', 'west'], (string) $metrics->count());
    check('history: with Wings\' memory and CPU', $metrics->firstWhere('shard', 'west')->memory_mb === 3072 && $metrics->firstWhere('shard', 'west')->cpu === 87.5);
    \Ginjer\Network\Models\ShardMetric::create(['network_id' => $network->id, 'shard' => 'west', 'recorded_at' => now()->subDays(8)]);
    $health->check($network);
    check('history: rows older than a week are dropped', \Ginjer\Network\Models\ShardMetric::where('network_id', $network->id)->where('recorded_at', '<', now()->subDays(7))->doesntExist());
    Busy::stop($network->id);
    $state[$west->uuid] = 'running';
    $state[$east->uuid] = 'running';

    // ---------------- backups
    $log = [];
    $network->update(['backup_keep' => 2]);
    $result = app(NetworkBackups::class)->take($network->fresh());
    $group = $result['backup'];
    check('backup: every member backed up', count($group->backups) === 5 && collect($log)->filter(fn ($l) => str_starts_with($l, 'backup'))->count() === 5, json_encode([$group->backups, $result['problems']]));
    check('backup: leader saves Nodes and the world first, followers save their world',
        in_array('command west nodesadmin save + save-all flush', $log, true) && in_array('command east save-all flush', $log, true), json_encode($log));
    check('backup: offline shards aren\'t asked to save', !collect($log)->contains(fn ($l) => str_starts_with($l, 'command north')));
    check('backup: saves happen before backups', array_search('command west nodesadmin save + save-all flush', $log) < array_search('backup west', $log));
    check('backup: Redis being unreachable is noted, not fatal', $group->status === 'running' && str_contains(implode(' ', $result['problems']), 'Redis'));
    Backup::whereIn('uuid', array_values($group->backups))->update(['completed_at' => now(), 'is_successful' => true, 'bytes' => 1048576]);
    $group->refreshStatus();
    check('backup: done once every server backup finished', $group->fresh()->status === 'done');

    app(NetworkBackups::class)->take($network->fresh());
    app(NetworkBackups::class)->take($network->fresh());
    check('backup: only the last 2 network backups are kept', NetworkBackup::where('network_id', $network->id)->count() === 2 && NetworkBackup::find($group->id) === null);
    check('backup: pruning deletes the server backups too', Backup::whereIn('uuid', array_values($group->backups))->count() === 0);

    $latest = NetworkBackup::where('network_id', $network->id)->latest('id')->first();
    try {
        app(NetworkBackups::class)->restore($latest, $user);
        check('restore: refuses a backup that isn\'t finished', false);
    } catch (RuntimeException $e) {
        check('restore: refuses a backup that isn\'t finished', str_contains($e->getMessage(), 'hasn\'t finished'));
    }
    Backup::whereIn('uuid', array_values($latest->backups))->update(['completed_at' => now(), 'is_successful' => true]);
    $log = [];
    $problems = app(NetworkBackups::class)->restore($latest->fresh(), $user);
    $stops = collect($log)->filter(fn ($l) => str_starts_with($l, 'power') && str_ends_with($l, 'stop'))->count();
    $restores = collect($log)->filter(fn ($l) => str_starts_with($l, 'restore'))->values();
    check('restore: every running server is stopped first', $stops === 4 && array_search($restores->first(), $log) > max(array_keys(array_filter($log, fn ($l) => str_ends_with($l, ' stop')))), json_encode($log));
    check('restore: every server restored exactly (truncate)', $problems === [] && $restores->count() === 5 && $restores->every(fn ($l) => str_ends_with($l, 'truncate=true')), json_encode([$problems, $restores]));
    check('restore: servers marked as restoring', Server::whereIn('id', [$west->id, $redis->id])->get()->every(fn ($s) => $s->status?->value === 'restoring_backup'));

    // ---------------- config sync
    $sync = app(\Ginjer\Network\Services\Ops\ConfigSync::class);
    $fs[$west->uuid]['plugins/Essentials/config.yml'] = "chat: on\n";
    $fs[$west->uuid]['plugins/Essentials/messages/en.yml'] = "hi: Hello\n";
    $fs[$west->uuid]['plugins/Essentials/messages/de.yml'] = "hi: Hallo\n";
    $fs[$east->uuid]['plugins/Essentials/config.yml'] = "chat: off\n";
    $fs[$east->uuid]['plugins/Essentials/messages/en.yml'] = "hi: Hello\n";
    $fs[$west->uuid]['reef.yml'] = 'shard: west';
    $fs[$east->uuid]['reef.yml'] = 'shard: east';
    $network->update(['synced_files' => "plugins/Essentials/config.yml\nplugins/Essentials/messages/\nreef.yml\nplugins/Nodes/config.yml\nplugins/Gone.yml"]);
    $c = $sync->compare($network->refresh());
    $rows = collect($c['files'])->keyBy('path');
    check('sync: the leader is the source by default', $c['source'] === 'west');
    check('sync: folders are expanded file by file', $rows->keys()->sort()->values()->all() === ['plugins/Essentials/config.yml', 'plugins/Essentials/messages/de.yml', 'plugins/Essentials/messages/en.yml'], $rows->keys()->toJson());
    check('sync: differences and missing copies are found', $rows['plugins/Essentials/config.yml']['different'] === ['east'] && $rows['plugins/Essentials/config.yml']['missing'] === ['north']
        && $rows['plugins/Essentials/messages/en.yml']['same'] === ['east'] && $rows['plugins/Essentials/messages/de.yml']['missing'] === ['east', 'north'], json_encode($c['files']));
    $skipped = implode(' | ', $c['skipped']);
    check('sync: per-shard files and missing paths are refused with a reason', str_contains($skipped, 'reef.yml: it holds') && str_contains($skipped, 'plugins/Nodes/config.yml: Nodes') && str_contains($skipped, 'plugins/Gone.yml: not on the source'), $skipped);
    $log = [];
    $r = $sync->sync($network);
    check('sync: copies only what differs', $r['copied'] === 5 && $r['failed'] === [], json_encode($r));
    check('sync: every shard now has the source\'s files', collect([$east, $north])->every(fn ($s) => ($fs[$s->uuid]['plugins/Essentials/config.yml'] ?? '') === "chat: on\n" && ($fs[$s->uuid]['plugins/Essentials/messages/de.yml'] ?? '') === "hi: Hallo\n"));
    check('sync: the old copy is kept', ($fs[$east->uuid]['plugins/Essentials/config.yml.ginjer-old'] ?? '') === "chat: off\n");
    check('sync: per-shard files and the proxy are untouched', $fs[$east->uuid]['reef.yml'] === 'shard: east' && !collect($log)->contains(fn ($l) => str_contains($l, ' proxy ') || str_contains($l, ' west ')), json_encode($log));
    check('sync: afterwards everything is the same', collect($sync->compare($network)['files'])->every(fn ($row) => $row['different'] === [] && $row['missing'] === []));
    $network->update(['sync_source_server_id' => $east->id]);
    check('sync: another source can be chosen', \Ginjer\Network\Services\Ops\ConfigSync::source($network->refresh())->is($east));
    $network->update(['sync_source_server_id' => null, 'synced_files' => null]);

    // ---------------- shared database
    $lp = "server: global\nstorage-method: h2\ndata:\n  address: localhost\n  database: minecraft\n  username: root\n  password: ''\n  table-prefix: 'luckperms_'\nmessaging-service: auto\nredis:\n  enabled: false\n  address: localhost\n  username: ''\n  password: ''\nrabbitmq:\n  enabled: false\n  address: localhost\n";
    $fakeDb = new \App\Models\Database();
    $fakeDb->forceFill(['database' => 's1_network', 'username' => 'u1_abc', 'password' => 'p@ss:"word', 'remote' => '%']);
    $fakeDb->setRelation('host', (new \App\Models\DatabaseHost())->forceFill(['name' => 'Main MySQL', 'host' => '10.0.0.5', 'port' => 3306]));
    $network->update(['redis_password' => 'rpass']);
    $out = \Ginjer\Network\Services\Ops\NetworkDatabase::luckPermsConfig($lp, $fakeDb, $network->refresh());
    $yaml = \Symfony\Component\Yaml\Yaml::parse($out);
    check('database: LuckPerms is pointed at MySQL', $yaml['storage-method'] === 'mysql' && $yaml['data']['address'] === '10.0.0.5:3306' && $yaml['data']['database'] === 's1_network'
        && $yaml['data']['username'] === 'u1_abc' && $yaml['data']['password'] === 'p@ss:"word', $out);
    check('database: LuckPerms sends changes over the network\'s Redis', $yaml['messaging-service'] === 'redis' && $yaml['redis']['enabled'] === true && $yaml['redis']['address'] === '127.0.0.1:1' && $yaml['redis']['password'] === 'rpass');
    check('database: other LuckPerms settings are kept', $yaml['server'] === 'global' && $yaml['data']['table-prefix'] === 'luckperms_' && $yaml['rabbitmq']['enabled'] === false && $yaml['rabbitmq']['address'] === 'localhost');
    check('database: no network database yet', \Ginjer\Network\Services\Ops\NetworkDatabase::database($network) === null);
    check('database: the leader owns it', \Ginjer\Network\Services\Ops\NetworkDatabase::owner($network)->is($west));
    $host = \App\Models\DatabaseHost::forceCreate(['name' => 'ops-db', 'host' => '10.0.0.5', 'port' => 3306, 'username' => 'root', 'password' => 'x']);
    $db = \App\Models\Database::forceCreate(['server_id' => $west->id, 'database_host_id' => $host->id, 'database' => 's' . $west->id . '_network', 'username' => 'u_test', 'password' => 'secret', 'remote' => '%']);
    $network->update(['database_id' => $db->id]);
    $fs[$west->uuid]['plugins/LuckPerms/config.yml'] = $lp;
    $fs[$east->uuid]['plugins/LuckPerms/config.yml'] = $lp;
    $fs[$proxy->uuid]['plugins/luckperms/config.yml'] = $lp;
    $fs[$north->uuid]['plugins/LuckPerms/config.yml'] = "storage-method: h2\n";
    $results = collect(app(\Ginjer\Network\Services\Ops\NetworkDatabase::class)->setUpLuckPerms($network->refresh()))->keyBy('server');
    check('database: LuckPerms set up on the shards that have it, and on the proxy', $results['west']['ok'] && $results['east']['ok'] && $results['proxy']['ok']
        && str_contains($fs[$east->uuid]['plugins/LuckPerms/config.yml'], 'storage-method: mysql') && str_contains($fs[$proxy->uuid]['plugins/luckperms/config.yml'], 'password: secret'), $results->toJson());
    check('database: a config missing settings is refused, not half changed', !$results['north']['ok'] && str_contains($results['north']['message'], 'data.address') && $fs[$north->uuid]['plugins/LuckPerms/config.yml'] === "storage-method: h2\n", $results->toJson());
    unset($fs[$north->uuid]['plugins/LuckPerms/config.yml']);
    $results = collect(app(\Ginjer\Network\Services\Ops\NetworkDatabase::class)->setUpLuckPerms($network))->keyBy('server');
    check('database: a shard without LuckPerms is reported, Redis isn\'t', !$results['north']['ok'] && str_contains($results['north']['message'], 'start the shard once') && !$results->has('redis'));
    check('database: the old LuckPerms config is kept', ($fs[$east->uuid]['plugins/LuckPerms/config.yml.ginjer-old'] ?? '') === $lp);
    check('database: setting up twice changes nothing', $results['east']['message'] === 'already set up');
    check('database: details for other plugins', \Ginjer\Network\Services\Ops\NetworkDatabase::details($db->fresh('host'))['jdbc'] === 'jdbc:mysql://10.0.0.5:3306/s' . $west->id . '_network');

    // ---------------- console
    $state[$west->uuid] = 'running';
    $state[$east->uuid] = 'running';
    $state[$proxy->uuid] = 'running';
    $state[$north->uuid] = 'offline';
    $fs[$west->uuid]['logs/latest.log'] = "[09:00:01 INFO]: west starting\n[09:00:05 WARN]: west warning\n";
    $fs[$east->uuid]['logs/latest.log'] = "[09:00:03 INFO]: east starting\n";
    $fs[$proxy->uuid]['logs/latest.log'] = "[09:00:04 INFO]: proxy up\n";
    $console = app(\Ginjer\Network\Services\Ops\NetworkConsole::class);
    $out = $console->lines($network->refresh());
    check('console: every shard and the proxy, in time order', array_map(fn ($l) => $l['server'] . ':' . substr($l['text'], 1, 8), $out['lines']) === ['west:09:00:01', 'east:09:00:03', 'proxy:09:00:04', 'west:09:00:05'], json_encode($out));
    check('console: a server without a log says so', ($out['errors']['north'] ?? '') === 'no log yet');
    check('console: only the chosen servers', array_unique(array_column($console->lines($network, 300, ['east'])['lines'], 'server')) === ['east']);
    $log = [];
    $sent = $console->send($network, '/say hi', ['west', 'east', 'north']);
    check('console: a command goes to the chosen running servers', $sent['sent'] === ['east', 'west'] && $sent['failed'] === ['north'] && in_array('command west say hi', $log, true), json_encode([$sent, $log]));
    check('console: in the network\'s targets, shards then the proxy', array_keys(\Ginjer\Network\Services\Ops\NetworkConsole::targets($network)) === ['east', 'north', 'west', 'proxy']);

    // ---------------- maintenance
    foreach ([$west, $east, $north] as $s) {
        $fs[$s->uuid]['server.properties'] = "white-list=false\nserver-port=25565\n";
    }
    $fs[$east->uuid]['server.properties'] = "white-list=true\nserver-port=25566\n"; // east already uses a whitelist
    $fs[$proxy->uuid]['velocity.toml'] = "bind = \"0.0.0.0:25577\"\nmotd = \"<#09add3>A Velocity Server\"\nshow-max-players = 500\n[servers]\nwest = \"10.2.0.1:25565\"\n";
    $network->update(['maintenance_allow' => "Steve\nAlex, bad;name", 'maintenance_motd' => '<red>Fixing things']);
    check('maintenance: only real names are allowed', \Ginjer\Network\Services\Ops\Maintenance::allowed($network) === ['Steve', 'Alex']);
    $log = [];
    $report = app(\Ginjer\Network\Services\Ops\Maintenance::class)->enable($network->refresh());
    check('maintenance: running shards whitelist the allowed players and turn it on', in_array('command west whitelist add Steve + whitelist add Alex + whitelist on', $log, true), json_encode($log));
    check('maintenance: an offline shard starts with the whitelist on', str_contains($fs[$north->uuid]['server.properties'], 'white-list=true'));
    check('maintenance: the proxy shows the maintenance MOTD and reloads', str_contains($fs[$proxy->uuid]['velocity.toml'], 'motd = "<red>Fixing things"') && in_array('command proxy velocity reload', $log, true)
        && $fs[$proxy->uuid]['velocity.toml.ginjer-motd'] === 'motd = "<#09add3>A Velocity Server"', $fs[$proxy->uuid]['velocity.toml']);
    check('maintenance: the network knows', $network->refresh()->maintenance === true);
    app(\Ginjer\Network\Services\Ops\Maintenance::class)->enable($network); // twice: the original MOTD must survive
    $log = [];
    $report = app(\Ginjer\Network\Services\Ops\Maintenance::class)->disable($network);
    check('maintenance: over: whitelists off, but east keeps its own', in_array('command west whitelist off', $log, true) && !collect($log)->contains(fn ($l) => str_starts_with($l, 'command east whitelist')), json_encode([$log, $report]));
    check('maintenance: over: the original MOTD is back', str_contains($fs[$proxy->uuid]['velocity.toml'], 'motd = "<#09add3>A Velocity Server"') && !isset($fs[$proxy->uuid]['velocity.toml.ginjer-motd']));
    check('maintenance: over: the offline shard too, and the markers are gone', str_contains($fs[$north->uuid]['server.properties'], 'white-list=false') && !isset($fs[$west->uuid][\Ginjer\Network\Services\Ops\Maintenance::MARKER]));

    // ---------------- war mode
    $warReef = "lag:\n  dynamic-distance:\n    # Turn it on or off.\n    enabled: false\n    min-view-distance: 5\n    min-simulation-distance: 3\n    lower-above-mspt: 45.0\n    raise-below-mspt: 35.0\n    raise-after-seconds: 60\n  entity-clearer:\n    scheduled:\n      enabled: false\n      every-minutes: 30\n      warn-seconds: 60\n    chunk-limits:\n      enabled: true\n      items: 300\n      arrows: 100\n      xp: 100\n";
    $warNodes = "maxConcurrentAttacks: 0\nexplodeChests: true\nsharding:\n  role: follower\n";
    $before = [];
    foreach ([$west, $east, $north] as $s) {
        $before[$s->uuid] = [$fs[$s->uuid]['reef.yml'] ?? null, $fs[$s->uuid]['plugins/nodes/config.yml'] ?? null];
        $fs[$s->uuid]['reef.yml'] = $warReef;
        $fs[$s->uuid]['plugins/nodes/config.yml'] = $warNodes;
    }
    $state[$west->uuid] = 'running';
    $state[$east->uuid] = 'running';
    $state[$north->uuid] = 'offline';
    $network->update(['backup_before_risky' => false, 'war_settings' => ['nodes_max_attacks' => 3, 'nodes_explode_chests' => false]]);
    $war = app(\Ginjer\Network\Services\War\WarMode::class);
    $log = [];
    \Illuminate\Support\Carbon::setTestNow(now()->subMinutes(10)); // the war started ten minutes ago
    $report = $war->enable($network->refresh());
    \Illuminate\Support\Carbon::setTestNow();
    \Ginjer\Network\Models\ShardMetric::where('network_id', $network->id)->delete(); // only these rows
    foreach (range(0, 7) as $m) { // what the health check recorded meanwhile: east lags in the last three minutes
        foreach (['west' => [19.9, 30.0, 20], 'east' => [$m >= 5 ? 13.0 : 19.5, $m >= 5 ? 88.0 : 34.0, 25]] as $shard => [$tps, $mspt, $players]) {
            \Ginjer\Network\Models\ShardMetric::create(['network_id' => $network->id, 'shard' => $shard, 'recorded_at' => now()->subMinutes(9 - $m), 'tps' => $tps, 'mspt' => $mspt, 'players' => $players + $m]);
        }
    }
    check('war: the network knows', $network->refresh()->war_mode === true && $network->war_started_at !== null);
    check('war: Reef\'s settings change on every shard, the offline one too', collect([$west, $east, $north])->every(fn ($s) => str_contains($fs[$s->uuid]['reef.yml'], "enabled: true\n    min-view-distance: 4") && str_contains($fs[$s->uuid]['reef.yml'], 'items: 100') && str_contains($fs[$s->uuid]['reef.yml'], '# Turn it on or off.')), $fs[$west->uuid]['reef.yml']);
    check('war: Nodes\' chosen settings change, the rest of its config doesn\'t', $fs[$west->uuid]['plugins/nodes/config.yml'] === "maxConcurrentAttacks: 3\nexplodeChests: false\nsharding:\n  role: follower\n", $fs[$west->uuid]['plugins/nodes/config.yml']);
    check('war: running shards reload both plugins and clear the ground', in_array('command west reef reload + nodesadmin reload config + reef clear all 15', $log, true), json_encode($log));
    check('war: an offline shard is told it will use them when it starts', collect($report)->contains(fn ($l) => str_starts_with($l, 'north: offline')), json_encode($report));
    $log = [];
    $again = $war->enable($network);
    check('war: starting twice changes nothing and keeps what was saved', $again === ['War mode is already on.'] && $log === [] && ($network->refresh()->war_saved[(string) $west->id]['reef.yml']['lag.dynamic-distance.enabled'] ?? null) === false);
    check('war: the checklist works with no Redis, and says so', collect($war->checklist($network))->contains(fn ($r) => $r['level'] === 'bad' && str_contains($r['title'], 'Redis')));
    check('war: the live table has every shard', array_column($war->live($network), 'shard') === ['east', 'north', 'west']);
    $log = [];
    $report = $war->disable($network);
    check('war: ending puts every file back exactly', collect([$west, $east, $north])->every(fn ($s) => $fs[$s->uuid]['reef.yml'] === $warReef && $fs[$s->uuid]['plugins/nodes/config.yml'] === $warNodes), json_encode([$report, $network->war_saved, $fs[$west->uuid]['reef.yml'], $fs[$west->uuid]['plugins/nodes/config.yml']]));
    $past = \Ginjer\Network\Models\NetworkWar::where('network_id', $network->id)->whereNotNull('ended_at')->oldest('id')->first();
    check('war history: the war is kept with its settings and what the shards did', $past !== null && $past->stats['minutes'] === 8 && $past->stats['lag_minutes'] === 3 && $past->stats['worst_shard'] === 'east'
        && (float) $past->stats['min_tps'] === 13.0 && $past->stats['peak_players'] === 59 && $past->settings['nodes_max_attacks'] === 3, json_encode($past?->only(['stats', 'settings'])));
    check('war history: ending says how it went', collect($report)->contains(fn ($l) => str_contains($l, 'The war: 8 minutes, up to 59 players, worst TPS 13, 3 minute(s)')), json_encode($report));
    check('war history: the page\'s list has it', count(\Ginjer\Network\Services\War\WarHistory::recent($network)) === 1);
    check('war: ending reloads the running shards and clears the saved values', in_array('command west reef reload + nodesadmin reload config', $log, true) && $network->refresh()->war_mode === false && $network->war_saved === null);

    // planned start and end, run by the scheduler
    $network->update(['war_start_at' => now()->subMinute(), 'war_end_at' => now()->addHour()]);
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:war');
    check('war: a planned start turns it on', $network->refresh()->war_mode === true && $network->war_start_at === null && $network->war_end_at !== null);
    $network->update(['war_end_at' => now()->subMinute()]);
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:war');
    check('war: a planned end turns it off and the files are back', $network->refresh()->war_mode === false && $network->war_end_at === null && $fs[$west->uuid]['reef.yml'] === $warReef);
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:war'); // nothing planned: nothing happens
    check('war: nothing planned, nothing done', $network->refresh()->war_mode === false);
    foreach ([$west, $east, $north] as $s) {
        [$reefBefore, $nodesBefore] = $before[$s->uuid];
        $reefBefore === null ? $fs[$s->uuid] = array_diff_key($fs[$s->uuid], ['reef.yml' => 1]) : $fs[$s->uuid]['reef.yml'] = $reefBefore;
        $nodesBefore === null ? $fs[$s->uuid] = array_diff_key($fs[$s->uuid], ['plugins/nodes/config.yml' => 1]) : $fs[$s->uuid]['plugins/nodes/config.yml'] = $nodesBefore;
    }
    $network->update(['backup_before_risky' => false, 'war_settings' => null]);

    // ---------------- players
    $fs[$west->uuid]['banned-players.json'] = json_encode([['uuid' => 'u1', 'name' => 'Griefer', 'created' => '2026-11-20 10:00:00 +0000', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'griefing']]);
    $fs[$east->uuid]['banned-players.json'] = json_encode([['uuid' => 'u1', 'name' => 'Griefer', 'created' => '2026-11-20 10:00:00 +0000', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'griefing'],
        ['uuid' => 'u2', 'name' => 'Spammer', 'created' => '2026-11-22 10:00:00 +0000', 'source' => 'admin', 'expires' => 'forever', 'reason' => 'spam']]);
    $bans = collect(app(\Ginjer\Network\Services\Players\PlayerAdmin::class)->bans($network))->keyBy('name');
    check('players: bans from every shard, newest first', $bans->keys()->all() === ['Spammer', 'Griefer'], $bans->toJson());
    check('players: a ban missing on some shards is shown', collect($bans['Spammer']['missing'])->sort()->values()->all() === ['north', 'west'] && $bans['Griefer']['missing'] === ['north'], $bans->toJson());
    $log = [];
    $result = app(\Ginjer\Network\Services\Players\PlayerAdmin::class)->ban($network, 'Spammer', "spam\nop me");
    check('players: a network ban is sent to every running shard', collect($result['done'])->sort()->values()->all() === ['east', 'west'] && $result['failed'] === ['north'] && in_array('command west ban Spammer spam op me', $log, true), json_encode([$result, $log]));
    $threw = false;
    try {
        app(\Ginjer\Network\Services\Players\PlayerAdmin::class)->kick($network, 'x; stop', 'west', '');
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check('players: a bad name never reaches a console', $threw);

    // ---------------- plugin updates
    $jar = tempnam(sys_get_temp_dir(), 'cool');
    $zip = new ZipArchive();
    $zip->open($jar, ZipArchive::OVERWRITE);
    $zip->addFromString('plugin.yml', "name: Cool\nversion: 1.0\nmain: x.Y\n");
    $zip->close();
    $coolJar = (string) file_get_contents($jar);
    @unlink($jar);
    $GLOBALS['coolSha'] = sha1($coolJar);
    $fs[$west->uuid]['plugins/Cool-1.0.jar'] = $coolJar;
    $fs[$east->uuid]['plugins/Cool-1.0.jar'] = $coolJar;
    $fs[$north->uuid]['plugins/Cool-1.0.jar'] = $coolJar . 'x'; // a different build on north
    $fs[$west->uuid]['version_history.json'] = json_encode(['currentVersion' => 'git-Reef-12 (MC: 1.21.4)']);
    $updates = app(\Ginjer\Network\Services\Ops\PluginUpdates::class);
    $rows = collect($updates->check($network))->keyBy('file');
    check('plugin updates: Reef, Nodes and GinjerMap are left to Update shards', !$rows->has('nodes-0.1.1.jar') && !$rows->has('ginjermap-0.1.1.jar') && $rows->has('Essentials.jar'), $rows->keys()->toJson());
    $cool = $rows['Cool-1.0.jar'] ?? [];
    check('plugin updates: found on Modrinth by its file, with the newer version', ($cool['name'] ?? '') === 'Cool' && $cool['version'] === '1.0' && $cool['source'] === 'Modrinth' && $cool['latest'] === '1.1' && $cool['status'] === 'update', json_encode($cool));
    check('plugin updates: a shard with a different copy is flagged', $cool['same'] === false && $rows['Essentials.jar']['same'] === true);
    check('plugin updates: unknown plugins say so', $rows['Essentials.jar']['status'] === 'unknown' && $rows['Essentials.jar']['source'] === null);
    $result = $updates->install($network, $cool, $user);
    check('plugin updates: installed on every shard that had it, the old jar kept', $result['done'] === ['east', 'north', 'west'] || $result['done'] === ['west', 'east', 'north'] || count($result['done']) === 3, json_encode($result));
    check('plugin updates: the new jar is in place', ($fs[$west->uuid]['plugins/Cool-1.1.jar'] ?? '') === 'COOL-1.1' && !isset($fs[$west->uuid]['plugins/Cool-1.0.jar']) && isset($fs[$west->uuid]['plugins/Cool-1.0.jar.ginjer-old']));

    // ---------------- rebalance: moving land between shards
    $payload = fn (string $data) => pack('N', strlen($data) + 1) . chr(2) . $data;
    $A = \Ginjer\Network\Services\Rebalance\Anvil::class;
    // r.-1.0: chunk x -32..-1. West owns x < 0 now; after, only x < -256 (chunk x < -16)
    $fs[$west->uuid]['world/region/r.-1.0.mca'] = $A::write([5 => ['payload' => $payload('west far chunk'), 'time' => 1], 20 => ['payload' => $payload('west near chunk, built on'), 'time' => 2]]);
    $fs[$west->uuid]['world/entities/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('west near entities'), 'time' => 2]]);
    $fs[$east->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('east stale copy'), 'time' => 1], 21 => ['payload' => $payload('east only'), 'time' => 1]]);
    $before = "- {server: west, min-x: -30000000, min-z: -30000000, max-x: 0, max-z: 30000000}\n- {server: east, min-x: 0, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n";
    $after = "- {server: west, min-x: -30000000, min-z: -30000000, max-x: -256, max-z: 30000000}\n- {server: east, min-x: -256, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n";
    $shardServers = ['west' => $west, 'east' => $east];
    $mover = app(\Ginjer\Network\Services\Rebalance\ChunkMover::class);
    $plan = $mover->plan($shardServers, 'world', new \Ginjer\Network\Services\Rebalance\ShardMap(\Ginjer\Network\Services\RegionList::parse($before)), new \Ginjer\Network\Services\Rebalance\ShardMap(\Ginjer\Network\Services\RegionList::parse($after)));
    check('rebalance: the chunks that change hands are found', array_keys($plan['moves']) === ['east'] && count($plan['moves']['east']['r.-1.0.mca']['west']) === 16 * 32 && $plan['files'] === 1, json_encode(array_map(fn ($f) => array_map(fn ($s) => array_map('count', $s), $f), $plan['moves'])));
    $copied = $mover->apply($shardServers, 'world', $plan['moves']);
    $eastChunks = $A::read($fs[$east->uuid]['world/region/r.-1.0.mca']);
    check('rebalance: the old owner\'s chunk replaces the stale copy', $copied === 1 && $eastChunks[20]['payload'] === $payload('west near chunk, built on'));
    check('rebalance: chunks that don\'t move are left alone', $eastChunks[21]['payload'] === $payload('east only') && !isset($eastChunks[5]));
    check('rebalance: entities move with the land', $A::read($fs[$east->uuid]['world/entities/r.-1.0.mca'])[20]['payload'] === $payload('west near entities'));
    check('rebalance: the changed file is kept as .ginjer-old', isset($fs[$east->uuid]['world/region/r.-1.0.mca.ginjer-old']) && !isset($fs[$west->uuid]['world/region/r.-1.0.mca.ginjer-old']));

    // the whole job: stop, move, new borders, push, start again
    $network->update(['regions' => "- {server: west, min-x: -30000000, min-z: -30000000, max-x: 0, max-z: 30000000}\n- {server: east, min-x: 0, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n- {server: north, min-x: 0, min-z: 30000000, max-x: 1000, max-z: 30000016}\n", 'world' => 'world']);
    $state[$west->uuid] = 'running';
    $state[$east->uuid] = 'running';
    $state[$north->uuid] = 'offline';
    $state[$proxy->uuid] = 'running';
    $fs[$east->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('east stale copy'), 'time' => 1]]);
    $log = [];
    $newRegions = "- {server: west, min-x: -30000000, min-z: -30000000, max-x: -256, max-z: 30000000}\n- {server: east, min-x: -256, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n- {server: north, min-x: 0, min-z: 30000000, max-x: 1000, max-z: 30000016}\n";
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, $newRegions, $user->id), 'handle']);
    $stopProxy = array_search('power proxy stop', $log, true);
    $firstCopy = collect($log)->search(fn ($l) => str_starts_with($l, 'write east world/region'));
    check('rebalance job: proxy and shards stopped before any world file is touched', $stopProxy !== false && $firstCopy !== false && $stopProxy < $firstCopy && array_search('power west stop', $log, true) < $firstCopy, json_encode($log));
    check('rebalance job: the new borders are saved', $network->refresh()->regions === $newRegions);
    check('rebalance job: the land moved', $A::read($fs[$east->uuid]['world/region/r.-1.0.mca'])[20]['payload'] === $payload('west near chunk, built on'));
    check('rebalance job: what was running runs again, leader first, proxy last', $state[$west->uuid] === 'running' && $state[$east->uuid] === 'running' && $state[$proxy->uuid] === 'running' && $state[$north->uuid] === 'offline'
        && array_search('power west start', $log, true) < array_search('power east start', $log, true) && array_search('power east start', $log, true) < array_search('power proxy start', $log, true), json_encode($log));
    check('rebalance job: in the activity log', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'rebalance')->where('level', 'success')->exists());
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, "- {server: nobody, min-x: 0, min-z: 0, max-x: 16, max-z: 16}\n", $user->id), 'handle']);
    check('rebalance job: invalid borders change nothing', $network->refresh()->regions === $newRegions && !collect($log)->contains(fn ($l) => str_contains($l, ' stop')), json_encode($log));

    // load sampling into the database
    \Ginjer\Network\Services\Rebalance\LoadSampler::store($network, ['0:0' => 2.0, '-1:3' => 1.0]);
    \Ginjer\Network\Services\Rebalance\LoadSampler::store($network, ['0:0' => 1.5]);
    $points = collect(\Ginjer\Network\Services\Rebalance\LoadSampler::points($network))->keyBy(fn ($p) => $p[0] . ':' . $p[1]);
    check('load: minutes add up per square, at its centre', $points->count() === 2 && $points['64:64'][2] === 3.5 && $points['-64:448'][2] === 1.0, $points->toJson());

    // ---------------- staff permissions
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions(); // a cache from an earlier, rolled-back run
    foreach (\Ginjer\Network\Policies\NetworkPolicy::PERMISSIONS as $permission) {
        \Spatie\Permission\Models\Permission::findOrCreate("$permission network", 'web');
    }
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $staffRole = Role::create(['name' => 'Moderator ' . Str::random(4), 'guard_name' => 'web']);
    $staffRole->givePermissionTo(['viewList network', 'view network', 'players network']);
    $staff = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'mod_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    $staff->syncRoles($staffRole);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $staff = $staff->fresh();
    check('staff: network permissions are listed for roles', in_array('console', Role::getPermissionList()['network'] ?? [], true));
    check('staff: a moderator sees the network and its players', $staff->can('viewAny', Network::class) && $staff->can('view', $network) && $staff->can('players', $network));
    check('staff: but can\'t restart, change or delete it', !$staff->can('control', $network) && !$staff->can('update', $network) && !$staff->can('console', $network) && !$staff->can('delete', $network));
    // control (power, updates, backups) is not the console: schedules run any console command
    $controlRole = Role::create(['name' => 'Operator ' . Str::random(4), 'guard_name' => 'web']);
    $controlRole->givePermissionTo(['viewList network', 'view network', 'control network']);
    $operator = User::forceCreate(['uuid' => Uuid::uuid4()->toString(), 'username' => 'op_' . Str::random(6), 'email' => Str::random(10) . '@example.com',
        'password' => bcrypt('x'), 'language' => 'en', 'oauth' => [], 'external_id' => null, 'is_managed_externally' => false]);
    $operator->syncRoles($controlRole);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $operator = $operator->fresh();
    $ability = (new ReflectionMethod(\Ginjer\Network\Filament\Admin\Resources\Networks\Pages\NetworkSchedulesPage::class, 'networkAbility'))->invoke((new ReflectionClass(\Ginjer\Network\Filament\Admin\Resources\Networks\Pages\NetworkSchedulesPage::class))->newInstanceWithoutConstructor());
    check('staff: someone who may control the network but not use its console can\'t reach schedules (they run console commands)', $operator->can('control', $network) && !$operator->can($ability, $network) && $ability === 'console');
    check('staff: root admins can do everything', $user->can('control', $network) && $user->can('console', $network) && $user->can('update', $network));

    // ---------------- test copy
    Server::created(function (Server $server) {
        $server->forceFill(['status' => null])->saveQuietly(); // Wings finishes a skip-scripts install at once
    });
    foreach (range(25600, 25610) as $port) {
        Allocation::forceCreate(['ip' => '10.2.0.1', 'port' => $port, 'node_id' => $node->id]);
    }
    $fs[$west->uuid]['world/level.dat'] = 'WEST-WORLD';
    $fs[$redis->uuid]['dump.rdb'] = 'REDIS-DATA';
    $network->update(['shared_player_data_folder' => '/shared/players', 'discord_webhook' => 'https://discord.com/api/webhooks/123/abc', 'health_alerts' => true]);
    $before = Server::count();
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\CopyNetwork($network->id, ['name' => 'ops-net test', 'memory_percent' => 50], $user->id), 'handle']);
    $copy = Network::where('test_of_network_id', $network->id)->first();
    check('test copy: a new network, marked as a copy', $copy !== null && $copy->name === 'ops-net test', (string) DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->first(fn ($d) => str_contains($d, 'Copying ops-net failed')));
    if ($copy) {
        $copyServers = $copy->load('members.server')->members->mapWithKeys(fn ($m) => [($m->shard_name ?? $m->role->value) => $m->server]);
        check('test copy: a new server for every server, with half the memory', Server::count() === $before + 5 && $copyServers['west']->memory === 2048 && $copyServers['west']->id !== $west->id);
        check('test copy: the same roles, shard names and leader', $copy->members->where('role', MemberRole::Shard)->pluck('shard_name')->sort()->values()->all() === ['east', 'north', 'west'] && $copy->leader()?->shard_name === 'west');
        check('test copy: the files are copied', ($fs[$copyServers['west']->uuid]['world/level.dat'] ?? '') === 'WEST-WORLD' && ($fs[$copyServers['redis']->uuid]['dump.rdb'] ?? '') === 'REDIS-DATA');
        check('test copy: its own Redis, not the real one', $copy->redis_port === $copyServers['redis']->allocation->port && $copy->redis_port !== $network->redis_port);
        check('test copy: no alerts, Discord or backups from the copy', !$copy->health_alerts && blank($copy->discord_webhook) && $copy->backup_every_hours === null);
        check('test copy: the real network\'s files are left as they were', !collect($fs[$west->uuid])->keys()->contains(fn ($k) => str_ends_with($k, '.tar.gz')) && $state[$west->uuid] === 'running');
        check('test copy: left stopped', $copyServers->every(fn ($s) => ($state[$s->uuid] ?? 'offline') === 'offline'));
        $note = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->first(fn ($d) => str_contains($d, 'Test copy of ops-net is ready'));
        check('test copy: warns about the shared player-data mount', $note !== null && str_contains($note, 'never the real network'), (string) $note);
    }

    // ---------------- safety: a backup first, undo, rehearsal
    $GLOBALS['backupsSucceed'] = true;
    Backup::created(function (Backup $backup) {
        // Wings reports back at once
        $backup->forceFill(['is_successful' => $GLOBALS['backupsSucceed'], 'completed_at' => now(), 'bytes' => 1024])->saveQuietly();
    });
    $network->refresh()->update(['backup_before_risky' => true]);
    $before = NetworkBackup::where('network_id', $network->id)->count();
    $group = app(NetworkBackups::class)->safetyBackup($network, 'testing');
    check('safety: a backup is taken and waited for', $group !== null && $group->status === 'done' && str_starts_with($group->name, 'Before testing') && NetworkBackup::where('network_id', $network->id)->count() === $before + 1);
    $GLOBALS['backupsSucceed'] = false;
    $log = [];
    $regionsNow = $network->regions;
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, str_replace('max-x: -256', 'max-x: -512', $regionsNow), $user->id), 'handle']);
    check('safety: a failed backup stops the rebalance before anything is stopped', $network->refresh()->regions === $regionsNow && !collect($log)->contains(fn ($l) => str_ends_with($l, ' stop')), json_encode($log));
    check('safety: and says why', DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->contains(fn ($d) => str_contains($d, 'The backup before rebalancing failed')));
    $GLOBALS['backupsSucceed'] = true;

    // rebalance, then undo it
    foreach ([$west, $east, $proxy] as $s) {
        $state[$s->uuid] = 'running';
    }
    $fs[$west->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('west owns this'), 'time' => 5], 30 => ['payload' => $payload('west also'), 'time' => 5]]);
    $fs[$east->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('east before'), 'time' => 1]]);
    unset($fs[$east->uuid]['world/region/r.-1.0.mca.ginjer-old'], $fs[$east->uuid]['world/entities/r.-1.0.mca']);
    $fs[$west->uuid]['world/entities/r.-1.0.mca'] = $A::write([30 => ['payload' => $payload('west entities'), 'time' => 5]]);
    $original = "- {server: west, min-x: -30000000, min-z: -30000000, max-x: 0, max-z: 30000000}\n- {server: east, min-x: 0, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n- {server: north, min-x: 0, min-z: 30000000, max-x: 1000, max-z: 30000016}\n";
    $network->update(['regions' => $original, 'last_rebalance' => null]);
    $eastBefore = $fs[$east->uuid]['world/region/r.-1.0.mca'];
    $backupsBefore = NetworkBackup::where('network_id', $network->id)->count();
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, $newRegions, $user->id), 'handle']);
    $last = $network->refresh()->last_rebalance;
    check('rebalance: a backup was taken first', NetworkBackup::where('network_id', $network->id)->count() === $backupsBefore + 1);
    check('rebalance: what changed is remembered for undo', ($last['before'] ?? null) === $original && collect($last['files'] ?? [])->contains(fn ($f) => $f['shard'] === 'east' && $f['path'] === 'world/region/r.-1.0.mca' && $f['backup'])
        && collect($last['files'])->contains(fn ($f) => $f['path'] === 'world/entities/r.-1.0.mca' && !$f['backup']), json_encode($last));
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, '', $user->id, true), 'handle']);
    check('undo: the old borders are back', $network->refresh()->regions === $original && $network->last_rebalance === null);
    check('undo: the old world files are back', ($fs[$east->uuid]['world/region/r.-1.0.mca'] ?? null) === $eastBefore && !isset($fs[$east->uuid]['world/region/r.-1.0.mca.ginjer-old']));
    check('undo: files that didn\'t exist before are removed', !isset($fs[$east->uuid]['world/entities/r.-1.0.mca']));
    check('undo: stopped, backed up and started again', in_array('power east stop', $log, true) && in_array('power east start', $log, true) && collect($log)->contains(fn ($l) => str_starts_with($l, 'backup ')), json_encode($log));
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\RebalanceNetwork($network->id, '', $user->id, true), 'handle']);
    check('undo: nothing to undo twice', !collect($log)->contains(fn ($l) => str_ends_with($l, ' stop')) && DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->contains(fn ($d) => str_contains($d, 'There is no rebalance to undo')));

    // a rehearsal: a test copy, then the copy is rebalanced
    $copies = Network::where('test_of_network_id', $network->id)->count();
    $backupsBefore = NetworkBackup::count();
    app()->call([new \Ginjer\Network\Jobs\CopyNetwork($network->id, ['name' => 'ops-net rehearsal', 'memory_percent' => 25, 'rehearse' => $newRegions], $user->id), 'handle']);
    $rehearsal = Network::where('name', 'ops-net rehearsal')->first();
    check('rehearse: a test copy rebalanced to the new borders', $rehearsal !== null && $rehearsal->regions === $newRegions && $rehearsal->last_rebalance !== null && Network::where('test_of_network_id', $network->id)->count() === $copies + 1);
    check('rehearse: the real network is unchanged and the copy needs no backup', $network->refresh()->regions === $original && NetworkBackup::count() === $backupsBefore);
    $network->update(['backup_before_risky' => false]);

    // ---------------- schedules
    $state[$west->uuid] = 'running';
    $state[$east->uuid] = 'running';
    $state[$north->uuid] = 'offline';
    $schedule = \Ginjer\Network\Models\NetworkSchedule::create(['network_id' => $network->id, 'name' => 'War warning', 'commands' => "/say War in 1 hour!\n\ntitle @a title \"War\"", 'targets' => 'shards', 'at_time' => now()->format('H:i')]);
    \Ginjer\Network\Models\NetworkSchedule::create(['network_id' => $network->id, 'name' => 'Later', 'commands' => 'say later', 'at_time' => now()->addMinutes(5)->format('H:i')]);
    \Ginjer\Network\Models\NetworkSchedule::create(['network_id' => $network->id, 'name' => 'Off', 'commands' => 'say off', 'at_time' => now()->format('H:i'), 'enabled' => false]);
    $log = [];
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:schedules');
    check('schedules: due commands run on every running shard, slashes and blank lines dropped', in_array('command west say War in 1 hour! + title @a title "War"', $log, true) && in_array('command east say War in 1 hour! + title @a title "War"', $log, true), json_encode($log));
    check('schedules: not the proxy, nor ones not due or switched off', !collect($log)->contains(fn ($l) => str_contains($l, 'proxy') || str_contains($l, 'later') || str_contains($l, 'say off')));
    $log = [];
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:schedules');
    check('schedules: once per minute', $log === [] && $schedule->refresh()->last_run_at !== null);
    $schedule->update(['targets' => 'proxy', 'last_run_at' => null]);
    $state[$proxy->uuid] = 'offline';
    \Illuminate\Support\Facades\Artisan::call('p:ginjer:schedules');
    check('schedules: when no server could run it, the activity log says so', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'schedule')->where('title', 'Scheduled "War warning" didn\'t run')->exists());
    $state[$proxy->uuid] = 'running';

    // ---------------- public status page
    $statusUrl = '/ginjer-status/' . \Ginjer\Network\Services\Status\StatusPage::token($network);
    // the controller is called directly: a full HTTP request through the kernel would end this test's database transaction
    check('status page: the public route is registered', \Illuminate\Support\Facades\Route::getRoutes()->getByName('ginjer-network.status')?->uri() === 'ginjer-status/{token}');
    $get = function (string $url) {
        try {
            return app()->call([app(\Ginjer\Network\Http\Controllers\StatusController::class), '__invoke'], ['token' => substr($url, strlen('/ginjer-status/'))]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            return new \Illuminate\Http\Response('', $exception->getStatusCode());
        }
    };
    check('status page: hidden until it\'s made public', $get($statusUrl)->getStatusCode() === 404);
    $network->update(['status_public' => true]);
    Cache::flush();
    $response = $get($statusUrl);
    check('status page: public, without logging in', $response->getStatusCode() === 200 && str_contains($response->getContent(), 'ops-net') && str_contains($response->getContent(), 'west'), substr($response->getContent(), 0, 300));
    check('status page: says when it can\'t tell', str_contains($response->getContent(), 'Status unknown')); // Redis isn't reachable in this test
    check('status page: no server names or addresses', !str_contains($response->getContent(), '10.2.0.1') && !str_contains($response->getContent(), 'redis'));
    $json = json_decode($get($statusUrl . '.json')->getContent(), true);
    check('status page: as JSON too', ($json['name'] ?? '') === 'ops-net' && count($json['shards']) === 3 && array_key_exists('uptime', $json), json_encode($json));
    check('status page: outages from the health checks', collect($json['incidents'])->contains(fn ($i) => $i['shard'] === 'east'), json_encode($json['incidents']));
    check('status page: a wrong address is a 404', $get('/ginjer-status/' . str_repeat('a', 32))->getStatusCode() === 404);

    // ---------------- node capacity
    $capacity = app(\Ginjer\Network\Services\Ops\NodeCapacity::class);
    $nodeRows = collect($capacity->nodes(false))->keyBy('name');
    $opsNode = $nodeRows['ops-node'] ?? null;
    check('capacity: memory given out against the node\'s limit', $opsNode !== null && $opsNode['memory']['limit'] === 65536 && $opsNode['memory']['given'] === (int) Server::where('node_id', $node->id)->sum('memory'), json_encode($opsNode));
    check('capacity: free ports counted', $opsNode['ports'] === Allocation::where('node_id', $node->id)->whereNull('server_id')->count());
    $netRow = collect($capacity->networks($nodeRows->values()->all()))->firstWhere('network', 'ops-net');
    $expected = min(intdiv($opsNode['memory']['free'], 4096), intdiv($opsNode['disk']['free'], 10000), $opsNode['ports']);
    check('capacity: how many more shards of the usual size fit', $netRow !== null && $netRow['memory'] === 4096 && ($expected > 0 ? in_array("ops-node ($expected)", $netRow['fits'], true) : !collect($netRow['fits'])->contains(fn ($f) => str_starts_with($f, 'ops-node'))), json_encode([$netRow, $expected]));

    // ---------------- TPS and tick time, and the plugin advisor
    $metrics = app(\Ginjer\Network\Services\Perf\ServerMetrics::class);
    $fresh = ['generated' => now()->getTimestampMs() - 3000, 'tps' => ['1m' => 19.8, '5m' => 19.5, '15m' => 19.9], 'mspt' => 31.2, 'mspt_1m_avg' => 30.0, 'mspt_1m_max' => 66.0, 'players' => 9, 'entities' => 4000,
        'tile_entities' => 800, 'loaded_chunks' => 1500, 'memory_used_mb' => 2000, 'memory_max_mb' => 4096, 'view_distance' => 8, 'simulation_distance' => 6];
    $fs[$east->uuid]['reef-metrics.json'] = json_encode($fresh);
    $reefNow = $metrics->reef($east);
    check('metrics: what Reef wrote a few seconds ago', $reefNow !== null && $reefNow['tps']['5m'] === 19.5 && $reefNow['age'] <= 10, json_encode($reefNow));
    $fs[$east->uuid]['reef-metrics.json'] = json_encode(['generated' => now()->getTimestampMs() - 600000] + $fresh);
    check('metrics: a file from ten minutes ago is from a server that isn\'t running', $metrics->reef($east) === null);
    unset($fs[$east->uuid]['reef-metrics.json']);
    check('metrics: no file means not Reef', $metrics->reef($east) === null);
    \Ginjer\Network\Models\ShardMetric::where('network_id', $network->id)->delete();
    foreach (range(1, 8) as $m) {
        \Ginjer\Network\Models\ShardMetric::create(['network_id' => $network->id, 'shard' => 'east', 'recorded_at' => now()->subMinutes($m), 'tps' => 16.5, 'mspt' => 64.0, 'players' => 25]);
        \Ginjer\Network\Models\ShardMetric::create(['network_id' => $network->id, 'shard' => 'west', 'recorded_at' => now()->subMinutes($m), 'tps' => 20.0, 'mspt' => 12.0, 'players' => 5]);
    }
    $fs[$east->uuid]['reef-metrics.json'] = json_encode($fresh);
    $window = $metrics->window($east);
    check('metrics: a shard\'s minutes from the panel plus what its Reef adds', $window['samples'] === 8 && $window['tps_avg'] === 16.5 && $window['mspt_avg'] === 64.0 && $window['entities'] === 4000 && $window['view'] === 8, json_encode($window));
    check('metrics: and the suggestions from them', array_column(\Ginjer\Network\Services\Perf\Diagnosis::suggest($window), 'id') === ['lagging'] || in_array('lagging', array_column(\Ginjer\Network\Services\Perf\Diagnosis::suggest($window), 'id'), true));
    $windows = \Ginjer\Network\Services\Perf\NetworkSummary::windows($network->refresh());
    check('network card: every shard\'s numbers, and east is far busier than west', array_keys($windows) === ['east', 'north', 'west'] && array_column(\Ginjer\Network\Services\Perf\Diagnosis::imbalance($windows), 'id') === ['imbalance']);
    $summary = (string) \Ginjer\Network\Services\Perf\NetworkSummary::html($network);
    check('network card: html with the numbers and the way out', str_contains($summary, '16.5') && str_contains($summary, 'Open Rebalance shards'));
    Cache::flush();
    $live = \Ginjer\Network\Services\Perf\ServerMetrics::live($network);
    check('network list: Redis unreachable shows nothing, not an error', $live['shards'] === 3 && $live['reporting'] === 0 && $live['tps'] === null && $live['players'] === 0);
    unset($fs[$east->uuid]['reef-metrics.json']);

    // the plugin advisor on east, with real jars
    $makeJar = function (string $yaml): string {
        $tmp = tempnam(sys_get_temp_dir(), 'jar');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('plugin.yml', $yaml);
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    };
    $eastBefore = $fs[$east->uuid];
    $fs[$east->uuid]['plugins/Vault.jar'] = $makeJar("name: Vault\nversion: 1.7.3\nmain: a.V\napi-version: 1.13\n");
    $fs[$east->uuid]['plugins/ChestShop.jar'] = $makeJar("name: ChestShop\nversion: 3.12.2\nmain: a.C\napi-version: 1.13\ndepend: [Vault]\n");
    $fs[$east->uuid]['plugins/Essentials.jar'] = $makeJar("name: Essentials\nversion: 2.20.1\nmain: a.E\napi-version: 1.13\n");
    $fs[$east->uuid]['plugins/ClearLag.jar'] = $makeJar("name: ClearLag\nversion: 3.2\nmain: a.L\n");
    $fs[$east->uuid]['plugins/spark.jar'] = $makeJar("name: spark\nversion: 1.10\nmain: a.S\napi-version: 1.13\n");
    $fs[$east->uuid]['plugins/nodes-0.1.1.jar'] = $makeJar("name: Nodes\nversion: 0.1.1\nmain: a.N\napi-version: 1.13\n");
    unset($fs[$east->uuid]['plugins/spark.jar.disabled']);
    $fs[$east->uuid]['plugins/Essentials/config.yml'] = "# Should Essentials automatically remove AFK status when a player moves?\n# Disable this to reduce server lag.\ncancel-afk-on-move: true\n\nauto-afk: 300\n";
    $fs[$east->uuid]['plugins/ChestShop/config.yml'] = "# Disable this to improve performance.\nLOG_TO_FILE: true\n";
    $fs[$east->uuid]['reef.yml'] = 'sharding: {}';
    $fs[$east->uuid]['version_history.json'] = json_encode(['currentVersion' => 'git-Reef-12 (MC: 1.21.11)']);
    $fs[$east->uuid]['logs/latest.log'] = "[10:05:00 ERROR]: Could not pass event BlockBreakEvent to ChestShop v3.12.2\njava.lang.NullPointerException: sign\n";
    $advisor = app(\Ginjer\Network\Services\Plugins\ServerAdvisor::class);
    $inv = collect($advisor->inventory($east))->keyBy('name');
    check('advisor: plugins described by their own plugin.yml, switched-off ones too', $inv['ChestShop']['depend'] === ['Vault'] && $inv['ChestShop']['api'] === '1.13' && $inv['ClearLag']['api'] === null && $inv['Nodes']['enabled'], $inv->keys()->toJson());
    $result = $advisor->analyze($east);
    $found = collect($result['findings'])->keyBy('id');
    check('advisor: legacy and Reef-overlap findings from the jars and reef.yml', $found->has('legacy:ClearLag') && $found->has('reef-clearer:ClearLag') && $result['minecraft'] === '1.21.11', $found->keys()->toJson());
    check('advisor: settings the plugins\' own comments flag, with a value only where the comment says so', collect($result['hints'])->pluck('suggest', 'key')->sortKeys()->all() === ['LOG_TO_FILE' => 'false', 'cancel-afk-on-move' => 'false']);
    check('advisor: the last check is kept for the page', \Ginjer\Network\Services\Plugins\ServerAdvisor::latest($east)['generated'] === $result['generated']);

    // a profile: spark is asked, the panel finds the new file by listing the folder, reads it, deletes it
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\RunPluginAdvisor($east->id, $user->id, 120), 'handle']);
    $after = \Ginjer\Network\Services\Plugins\ServerAdvisor::latest($east);
    check('profile: spark was started for the time asked, saving to a file', in_array('command east spark profiler start --timeout 120 --save-to-file', $log, true), json_encode($log));
    check('profile: read, and the file removed afterwards', ($after['profile']['plugins']['ChestShop']['ms'] ?? 0) === 86.0 && !collect(array_keys($fs[$east->uuid]))->contains(fn ($f) => str_ends_with($f, '.sparkprofile')));
    $slow = collect($after['findings'])->keyBy('id');
    check('profile: ChestShop at 21% is a finding that rests on the profile, and its error log', $slow->has('slow:ChestShop') && in_array('spark profile: 22% of the server thread', $slow['slow:ChestShop']['evidence'], true));
    check('profile: ChestShop has a setting to try first, and may also be switched off since nothing needs it; Vault is needed by ChestShop', $slow['slow:ChestShop']['action']['type'] === 'configure' && $slow['slow:ChestShop']['action']['rules'] === ['LOG_TO_FILE'] && $slow['slow:ChestShop']['disable']['file'] === 'ChestShop.jar' && \Ginjer\Network\Services\Plugins\Advisor::blockedReason($after['plugins'], 'Vault.jar') === 'Not switched off: ChestShop needs it.');
    check('profile: the notification says how many findings', DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->contains(fn ($d) => str_contains($d, 'east: ') && str_contains($d, 'plugin finding')));
    check('profile: a quick re-check keeps the profile of the last day', \Ginjer\Network\Services\Plugins\ServerAdvisor::latest($east)['profile']['plugins']['ChestShop']['ms'] === 86.0 && ($advisor->analyze($east)['profile']['plugins']['Dynmap']['ms'] ?? 0) === 48.0);
    $GLOBALS['sparkWritesNothing'] = true;
    $failure = null;
    try {
        $advisor->profile($east, 60);
    } catch (RuntimeException $exception) {
        $failure = $exception->getMessage();
    }
    $GLOBALS['sparkWritesNothing'] = false;
    $GLOBALS['sparkRunning'] = true;
    $busy = null;
    try {
        $advisor->profile($east, 60);
    } catch (RuntimeException $exception) {
        $busy = $exception->getMessage();
    }
    $GLOBALS['sparkRunning'] = false;
    check('profile: spark already running one is reported at once, not after minutes of waiting', $busy !== null && str_contains($busy, 'already running a profile') && !collect($fs[$east->uuid])->keys()->contains(fn ($f) => str_ends_with($f, '.sparkprofile')), (string) $busy);
    check('profile: when spark writes nothing it says so', $failure !== null && str_contains($failure, 'spark didn\'t write a profile'), (string) $failure);

    // buttons: switching off, changing a setting
    $actions = app(\Ginjer\Network\Services\Plugins\PluginActions::class);
    $blocked = null;
    try {
        $actions->switch($east, 'Vault.jar', false);
    } catch (RuntimeException $exception) {
        $blocked = $exception->getMessage();
    }
    check('actions: a plugin another one needs is refused even if the page was out of date', $blocked === 'Not switched off: ChestShop needs it.' && isset($fs[$east->uuid]['plugins/Vault.jar']));
    $nodesBlocked = null;
    try {
        $actions->switch($east, 'nodes-0.1.1.jar', false);
    } catch (RuntimeException $exception) {
        $nodesBlocked = $exception->getMessage();
    }
    check('actions: the network\'s own plugins are never switched off from here', str_contains((string) $nodesBlocked, 'network setup'));
    $actions->switch($east, 'ClearLag.jar', false);
    check('actions: switched off by renaming, nothing deleted', isset($fs[$east->uuid]['plugins/ClearLag.jar.disabled']) && !isset($fs[$east->uuid]['plugins/ClearLag.jar']) && \Ginjer\Network\Services\Plugins\ServerAdvisor::latest($east) === null);
    $actions->switch($east, 'ClearLag.jar.disabled', true);
    check('actions: and back on', isset($fs[$east->uuid]['plugins/ClearLag.jar']));

    $original = $fs[$east->uuid]['plugins/Essentials/config.yml'];
    $set = $actions->setSetting($east, 'plugins/Essentials/config.yml', 'cancel-afk-on-move', 'off', false, $user->id);
    check('actions: a setting changed, one line, comments kept', $set['changed'] === ['east'] && $fs[$east->uuid]['plugins/Essentials/config.yml'] === str_replace('cancel-afk-on-move: true', 'cancel-afk-on-move: false', $original));
    check('actions: backed up first, and undone with the optimizer\'s undo', app(\Ginjer\Network\Services\Optimizer\ServerOptimizer::class)->lastBackup($east, 'setting')?->files['plugins/Essentials/config.yml'] === $original && app(\Ginjer\Network\Services\Optimizer\ServerOptimizer::class)->lastBackup($east) === null && app(\Ginjer\Network\Services\Optimizer\ServerOptimizer::class)->revert($east, 'setting') === 1 && $fs[$east->uuid]['plugins/Essentials/config.yml'] === $original);
    $refused = null;
    try {
        $actions->setSetting($east, 'plugins/Essentials/config.yml', 'auto-afk', 'soon', false, $user->id);
    } catch (RuntimeException $exception) {
        $refused = $exception->getMessage();
    }
    check('actions: a wrong kind of value is refused and nothing is written', $refused === 'This setting is a whole number.' && $fs[$east->uuid]['plugins/Essentials/config.yml'] === $original);
    $notYml = null;
    try {
        $actions->setSetting($east, 'server.properties', 'motd', 'x', false, $user->id);
    } catch (RuntimeException $exception) {
        $notYml = $exception->getMessage();
    }
    check('actions: only .yml files in plugins/', str_contains((string) $notYml, '.yml'));

    // on every shard: a file Config sync keeps the same is changed at its source and synced
    $fs[$west->uuid]['plugins/Essentials/config.yml'] = $original;
    $fs[$north->uuid]['plugins/Essentials/config.yml'] = $original;
    $network->update(['synced_files' => 'plugins/Essentials/config.yml', 'sync_source_server_id' => $west->id]);
    $log = [];
    $all = $actions->setSetting($east, 'plugins/Essentials/config.yml', 'auto-afk', '600', true, $user->id);
    check('actions: on every shard, a synced file is changed at the source and synced out', $all['changed'] === ['west'] && str_contains((string) $all['note'], 'Config sync') && str_contains($fs[$west->uuid]['plugins/Essentials/config.yml'], 'auto-afk: 600')
        && str_contains($fs[$east->uuid]['plugins/Essentials/config.yml'], 'auto-afk: 600') && str_contains($fs[$north->uuid]['plugins/Essentials/config.yml'], 'auto-afk: 600'), json_encode([$all, $fs[$east->uuid]['plugins/Essentials/config.yml']]));
    $network->update(['synced_files' => null, 'sync_source_server_id' => null]);
    $fs[$east->uuid]['plugins/Essentials/config.yml'] = $original;
    $each = $actions->setSetting($east, 'plugins/Essentials/config.yml', 'auto-afk', '120', true, $user->id);
    check('actions: not synced, every shard that has the file is changed', collect($each['changed'])->sort()->values()->all() === ['east', 'north', 'west'] && str_contains($fs[$north->uuid]['plugins/Essentials/config.yml'], 'auto-afk: 120'));
    check('actions: the network\'s activity log has it', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'settings')->exists() && \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'plugins')->where('title', 'like', 'ClearLag%')->exists());
    $fs[$east->uuid] = $eastBefore;
    unset($fs[$west->uuid]['plugins/Essentials/config.yml'], $fs[$north->uuid]['plugins/Essentials/config.yml']);
    \Ginjer\Network\Models\ShardMetric::where('network_id', $network->id)->delete();

    // ================= round 2: metrics, server list, installer, Plan, triggers, worlds
    $call = function (string $class, array $params = []) {
        try {
            return app()->call([app($class), '__invoke'], $params);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            return new \Illuminate\Http\Response('', $exception->getStatusCode());
        }
    };
    $metricsToken = \Ginjer\Network\Services\Metrics\PrometheusText::token($network);
    $status404 = fn ($r) => $r->getStatusCode() === 404;
    check('metrics: off until the network turns it on', $status404($call(\Ginjer\Network\Http\Controllers\MetricsController::class, ['token' => $metricsToken])));
    $network->update(['metrics_enabled' => true]);
    Cache::flush();
    $resp = $call(\Ginjer\Network\Http\Controllers\MetricsController::class, ['token' => $metricsToken]);
    check('metrics: Prometheus text, with the network\'s name, when it\'s on', $resp->getStatusCode() === 200 && str_starts_with((string) $resp->headers->get('Content-Type'), 'text/plain; version=0.0.4') && str_contains($resp->getContent(), 'ginjer_redis_up{network="ops-net"} 0') && str_contains($resp->getContent(), 'ginjer_network_shards{network="ops-net"} 3'), substr((string) $resp->getContent(), 0, 300));
    $bearer = \Illuminate\Http\Request::create('/ginjer-metrics', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $metricsToken]);
    app()->instance('request', $bearer);
    check('metrics: also as a bearer token', app()->call([app(\Ginjer\Network\Http\Controllers\MetricsController::class), '__invoke'], ['request' => $bearer])->getStatusCode() === 200);
    check('metrics: the status page\'s token and a wrong one are 404', $status404($call(\Ginjer\Network\Http\Controllers\MetricsController::class, ['token' => \Ginjer\Network\Services\Status\StatusPage::token($network)])) && $status404($call(\Ginjer\Network\Http\Controllers\MetricsController::class, ['token' => str_repeat('a', 40)])));
    $rotated = \Ginjer\Network\Services\Metrics\PrometheusText::token($network, true);
    check('metrics: a new token ends the old address', $rotated !== $metricsToken && $status404($call(\Ginjer\Network\Http\Controllers\MetricsController::class, ['token' => $metricsToken])));
    $network->update(['metrics_enabled' => false]);

    // the server list: message and icon on the proxy
    $state[$proxy->uuid] = 'running';
    $fs[$proxy->uuid]['velocity.toml'] = "bind = \"0.0.0.0:25577\"\nmotd = \"<#09add3>A Velocity Server\"\nshow-max-players = 500\n[servers]\nwest = \"10.2.0.1:25565\"\n";
    $branding = app(\Ginjer\Network\Services\Proxy\ProxyBranding::class);
    check('server list: the proxy\'s current message', $branding->motd($proxy) === '<#09add3>A Velocity Server');
    $log = [];
    $branding->setMotd($network->refresh(), "<gold>Ops <bold>Net</bold>\n<gray>Season 4");
    check('server list: a two-line message goes into velocity.toml on one line, and the proxy reloads', str_contains($fs[$proxy->uuid]['velocity.toml'], 'motd = "<gold>Ops <bold>Net</bold><newline><gray>Season 4"') && in_array('command proxy velocity reload', $log, true) && str_contains($fs[$proxy->uuid]['velocity.toml'], 'show-max-players = 500') && $branding->motd($proxy) === "<gold>Ops <bold>Net</bold>\n<gray>Season 4");
    check('server list: the old file is kept', str_contains($fs[$proxy->uuid]['velocity.toml.ginjer-old'], 'A Velocity Server'));
    $network->update(['maintenance' => true]);
    $blocked = null;
    try {
        $branding->setMotd($network->refresh(), 'x');
    } catch (RuntimeException $exception) {
        $blocked = $exception->getMessage();
    }
    check('server list: not while maintenance mode owns the message (its end would undo the edit)', str_contains((string) $blocked, 'Maintenance mode is on'));
    $network->update(['maintenance' => false]);
    $fs[$proxy->uuid]['velocity.toml'] = "motd = \"<red>A \\\"quoted\\\" one\" # the old one\nshow-max-players = 5\n";
    $branding->setMotd($network->refresh(), 'Plain');
    check('server list: a message with escaped quotes in it is replaced whole, not half', str_starts_with($fs[$proxy->uuid]['velocity.toml'], 'motd = "Plain"') && $branding->motd($proxy) === 'Plain' && str_contains($fs[$proxy->uuid]['velocity.toml'], 'show-max-players = 5'), $fs[$proxy->uuid]['velocity.toml']);
    $fs[$proxy->uuid]['velocity.toml'] = "motd = \"\"\"two\nlines\"\"\"\n";
    $odd = null;
    try {
        $branding->setMotd($network->refresh(), 'Plain');
    } catch (RuntimeException $exception) {
        $odd = $exception->getMessage();
    }
    check('server list: a velocity.toml it can\'t follow is refused and nothing is written', $odd !== null && str_contains($odd, 'no motd line') && str_contains($fs[$proxy->uuid]['velocity.toml'], 'two'), (string) $odd);
    $png = fn (int $w, int $h) => (function () use ($w, $h) {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $raw = '';
        for ($y = 0; $y < $h; $y++) {
            $raw .= "\0" . str_repeat("\x80", $w);
        }

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
    })();
    $branding->setIcon($network, $png(64, 64));
    check('server list: a 64x64 icon is saved as server-icon.png', ($fs[$proxy->uuid]['server-icon.png'] ?? '') === $png(64, 64));
    $branding->setIcon($network, $png(64, 64) . '');
    $badIcon = null;
    try {
        $branding->setIcon($network, $png(128, 128));
    } catch (RuntimeException $exception) {
        $badIcon = $exception->getMessage();
    }
    check('server list: another size is refused, the icon is left alone, the old one kept', str_contains((string) $badIcon, '64 by 64') && $fs[$proxy->uuid]['server-icon.png'] === $png(64, 64) && isset($fs[$proxy->uuid]['server-icon.png.ginjer-old']));
    unset($fs[$proxy->uuid]['server-icon.png'], $fs[$proxy->uuid]['server-icon.png.ginjer-old'], $fs[$proxy->uuid]['velocity.toml.ginjer-old']);

    // installing a plugin on every shard
    $installer = app(\Ginjer\Network\Services\Ops\NetworkInstaller::class);
    $search = $installer->search('cool', '1.21.11');
    check('installer: Modrinth\'s hits, without names that aren\'t plain', count($search) === 1 && $search[0]['slug'] === 'coolplug' && $search[0]['velocity'] === true && $search[0]['downloads'] === 12345);
    check('installer: too short a search asks nobody', $installer->search('c') === []);
    $fs[$west->uuid]['plugins/CoolPlug-1.0.jar'] = $makeJar("name: CoolPlug\nversion: 1.0\nmain: a.C\napi-version: 1.13\n");
    $fs[$east->uuid]['version_history.json'] = json_encode(['currentVersion' => 'git-Reef-12 (MC: 1.21.11)']);
    $log = [];
    $result = $installer->install($network->refresh(), 'coolplug', 'CoolPlug', true);
    check('installer: installed where it was missing, skipped where it was already', count($result['installed']) === 3 && collect($result['installed'])->contains(fn ($l) => str_starts_with($l, 'east')) && collect($result['skipped'])->contains(fn ($l) => str_starts_with($l, 'west: already')), json_encode($result));
    check('installer: each server downloads from Modrinth\'s CDN, the proxy its Velocity build', ($fs[$east->uuid]['plugins/CoolPlug-2.0.jar'] ?? '') === 'downloaded from https://cdn.modrinth.com/data/coolplug/versions/v2/CoolPlug-2.0.jar' && isset($fs[$proxy->uuid]['plugins/CoolPlug-Velocity-2.0.jar']) && !isset($fs[$west->uuid]['plugins/CoolPlug-2.0.jar']));
    $noProxy = $installer->install($network, 'coolplug', 'CoolPlug', false);
    check('installer: asked again, everything is skipped (the proxy not asked)', $noProxy['installed'] === [] && count($noProxy['skipped']) === 3);
    $tooOld = null;
    try {
        app(\Ginjer\Network\Services\Ops\ServerTools::class)->installFromModrinth($east, 'coolplug', ['paper'], '1.8');
    } catch (RuntimeException $exception) {
        $tooOld = $exception->getMessage();
    }
    check('installer: a plugin with no build for the server\'s Minecraft version is refused, not installed', str_contains((string) $tooOld, 'no paper build of coolplug for Minecraft 1.8'), (string) $tooOld);
    $bad = null;
    try {
        $installer->install($network, '../etc', 'x');
    } catch (InvalidArgumentException $exception) {
        $bad = true;
    }
    check('installer: only plain project names', $bad === true);
    foreach ([$west, $east, $north] as $s) {
        unset($fs[$s->uuid]['plugins/CoolPlug-1.0.jar'], $fs[$s->uuid]['plugins/CoolPlug-2.0.jar']);
    }
    unset($fs[$proxy->uuid]['plugins/CoolPlug-Velocity-2.0.jar'], $fs[$east->uuid]['version_history.json']);

    // Plan on the network database (config excerpts of Plan's own config.yml and bungeeconfig.yml)
    $planShard = "Server:\n  ServerName: Plan\nDatabase:\n  Type: SQLite\n  MySQL:\n    Host: localhost\n    Port: 3306\n    User: root\n    Password: minecraft\n    Database: Plan\nWebserver:\n  Port: 8804\n";
    $planProxy = "Network:\n  Name: Plan\nDatabase:\n  MySQL:\n    Host: localhost\n    Port: 3306\n    User: root\n    Password: minecraft\n    Database: Plan\n";
    $planDb = \App\Models\Database::forceCreate(['server_id' => $west->id, 'database_host_id' => (\App\Models\DatabaseHost::first() ?? \App\Models\DatabaseHost::forceCreate(['name' => 'plan-db', 'host' => '10.0.0.5', 'port' => 3306, 'username' => 'root', 'password' => 'x']))->id,
        'database' => 's' . $west->id . '_planet', 'username' => 'u_plan', 'password' => 'se"cret', 'remote' => '%']);
    $network->update(['database_id' => $planDb->id]);
    $fs[$west->uuid]['plugins/Plan/config.yml'] = $planShard;
    $fs[$east->uuid]['plugins/Plan/config.yml'] = $planShard;
    $fs[$proxy->uuid]['plugins/plan/config.yml'] = $planProxy;
    $fs[$north->uuid]['plugins/Plan/config.yml'] = "Server:\n  ServerName: Plan\nDatabase:\n  Type: SQLite\n"; // an old version: no MySQL section
    $plan = collect(app(\Ginjer\Network\Services\Ops\NetworkDatabase::class)->setUpPlan($network->refresh()))->keyBy('server');
    $wantShard = fn (string $name) => $planShard === '' ? '' : str_replace(['ServerName: Plan', 'Type: SQLite', 'Host: localhost', 'User: root', "Password: minecraft", 'Database: Plan'], ["ServerName: $name", 'Type: MySQL', 'Host: 10.0.0.5', 'User: u_plan', "Password: 'se\"cret'", 'Database: s' . $west->id . '_planet'], $planShard);
    check('plan: every shard points at the network database and is named after itself, nothing else changed', $fs[$west->uuid]['plugins/Plan/config.yml'] === $wantShard('west') && $fs[$east->uuid]['plugins/Plan/config.yml'] === $wantShard('east') && $plan['west']['ok'] && $plan['east']['ok'], $fs[$east->uuid]['plugins/Plan/config.yml']);
    check('plan: the proxy\'s config has no Database.Type and gets the network\'s name', str_contains($fs[$proxy->uuid]['plugins/plan/config.yml'], 'Name: ops-net') && str_contains($fs[$proxy->uuid]['plugins/plan/config.yml'], 'Host: 10.0.0.5') && !str_contains($fs[$proxy->uuid]['plugins/plan/config.yml'], 'Type:') && $plan['proxy']['ok']);
    check('plan: a config of another Plan version is refused and not touched', !$plan['north']['ok'] && str_contains($plan['north']['message'], 'Database.MySQL.Host') && $fs[$north->uuid]['plugins/Plan/config.yml'] === "Server:\n  ServerName: Plan\nDatabase:\n  Type: SQLite\n");
    check('plan: the old configs are kept and a second run changes nothing', isset($fs[$west->uuid]['plugins/Plan/config.yml.ginjer-old']) && collect(app(\Ginjer\Network\Services\Ops\NetworkDatabase::class)->setUpPlan($network))->keyBy('server')['west']['message'] === 'already set up');
    foreach ([$west, $east, $north] as $s) {
        unset($fs[$s->uuid]['plugins/Plan/config.yml'], $fs[$s->uuid]['plugins/Plan/config.yml.ginjer-old']);
    }
    unset($fs[$proxy->uuid]['plugins/plan/config.yml'], $fs[$proxy->uuid]['plugins/plan/config.yml.ginjer-old']);
    $network->update(['database_id' => null]);
    $planDb->delete();

    // triggers
    foreach ([$west, $east] as $s) {
        $state[$s->uuid] = 'running';
    }
    $state[$north->uuid] = 'offline';
    $network->update(['discord_webhook' => 'https://discord.com/api/webhooks/123/abc', 'discord_level' => 'off', 'join_feed' => false]);
    $cmdTrigger = \Ginjer\Network\Models\NetworkTrigger::create(['network_id' => $network->id, 'name' => 'Warn the shard', 'event' => 'shard.lag', 'action' => 'command', 'payload' => "/say {shard} is struggling!\nsay detail: {detail}", 'targets' => 'shard', 'cooldown_minutes' => 10]);
    $discordTrigger = \Ginjer\Network\Models\NetworkTrigger::create(['network_id' => $network->id, 'name' => 'Tell Discord', 'event' => 'shard.lag', 'action' => 'discord', 'payload' => '{network}: {shard} lags']);
    $log = [];
    $ran = \Ginjer\Network\Services\Triggers\TriggerEngine::onAlerts($network->refresh(), [['kind' => 'lag', 'shard' => 'east', 'body' => '12.0 TPS'], ['kind' => 'something_else', 'shard' => 'west']]);
    check('triggers: a lag alert runs the command only on the shard it\'s about, placeholders filled', in_array('command east say east is struggling! + say detail: 12.0 TPS', $log, true) && !collect($log)->contains(fn ($l) => str_starts_with($l, 'command west')), json_encode($log));
    check('triggers: and posts to Discord', in_array('discord shard.lag' === '' ? '' : 'discord A shard starts lagging', $log, true), json_encode($log));
    check('triggers: the activity log says it ran', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'trigger')->where('title', 'like', 'Trigger "Warn the shard" ran%')->exists());
    $log = [];
    \Ginjer\Network\Services\Triggers\TriggerEngine::fire($network, 'shard.lag', ['shard' => 'east']);
    check('triggers: the cooldown stops a second run', $log === [], json_encode($log));
    $cmdTrigger->refresh()->forceFill(['last_fired_at' => now()->subMinutes(11)])->save();
    \Ginjer\Network\Services\Triggers\TriggerEngine::fire($network, 'shard.lag', ['shard' => 'east']);
    check('triggers: after the cooldown it runs again', in_array('command east say east is struggling! + say detail:', $log, true));
    $cmdTrigger->refresh()->forceFill(['last_fired_at' => now()->subHours(2), 'fired_in_hour' => 12, 'hour_started_at' => now()->subMinutes(20)])->save();
    check('triggers: twelve runs in an hour is the most, whatever the cooldown', !\Ginjer\Network\Services\Triggers\TriggerEngine::allowed($cmdTrigger->refresh()));
    $cmdTrigger->forceFill(['fired_in_hour' => 12, 'hour_started_at' => now()->subMinutes(61)])->save();
    check('triggers: and the hour starts over', \Ginjer\Network\Services\Triggers\TriggerEngine::allowed($cmdTrigger->refresh()));
    $evil = \Ginjer\Network\Services\Triggers\TriggerEngine::fill('say {shard} {players} {network}', $network, ['shard' => 'ea st; stop', 'players' => ['Steve', 'x; op me', 'Alex_2']]);
    check('triggers: only plain shard and player names are put into a command', $evil === 'say  Steve, Alex_2 ops-net', $evil);
    \Ginjer\Network\Models\NetworkTrigger::create(['network_id' => $network->id, 'name' => 'Backup failed', 'event' => 'backup.failed', 'action' => 'command', 'payload' => 'say backup failed', 'targets' => 'shard']);
    $log = [];
    \Ginjer\Network\Services\Triggers\TriggerEngine::fire($network, 'backup.failed', ['detail' => 'x']);
    check('triggers: "the shard it\'s about" for an event about the whole network is reported, nothing sent', $log === [] && \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('title', 'Trigger "Backup failed" failed')->exists());
    $network->update(['discord_webhook' => null]);
    $discordTrigger->forceFill(['last_fired_at' => null])->save();
    \Ginjer\Network\Services\Triggers\TriggerEngine::fire($network->refresh(), 'shard.lag', ['shard' => 'east']);
    check('triggers: Discord without a webhook is reported, not silent', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('title', 'Trigger "Tell Discord" failed')->exists());

    // the join and leave feed
    $presenceNow = [['uuid' => 'u1', 'name' => 'Steve', 'shard' => 'west', 'ping' => 1, 'where' => null, 'staff' => false], ['uuid' => 'u2', 'name' => 'Alex', 'shard' => 'east', 'ping' => 1, 'where' => null, 'staff' => false]];
    $fakeNodes = new class($presenceNow) extends \Ginjer\Network\Services\NodesStatusService {
        public bool $reachable = true;

        public function __construct(public array $players) {}

        public function presence(\Ginjer\Network\Models\Network $network): array
        {
            return ['reachable' => $this->reachable, 'error' => null, 'players' => $this->players];
        }
    };
    $network->update(['discord_webhook' => 'https://discord.com/api/webhooks/123/abc', 'discord_level' => 'off', 'join_feed' => true]);
    \Ginjer\Network\Models\NetworkTrigger::create(['network_id' => $network->id, 'name' => 'Welcome', 'event' => 'players.joined', 'action' => 'command', 'payload' => 'say welcome {players}', 'targets' => 'shards', 'cooldown_minutes' => 1]);
    Cache::forget("ginjer-network:feed:{$network->id}");
    $log = [];
    \Ginjer\Network\Services\Triggers\JoinFeed::tick($network->refresh(), $fakeNodes);
    check('join feed: the first look only remembers who is online, nobody is announced', $log === []);
    $fakeNodes->players = [$presenceNow[0], ['uuid' => 'u3', 'name' => 'Bob', 'shard' => 'east', 'ping' => 1, 'where' => null, 'staff' => false]];
    \Ginjer\Network\Services\Triggers\JoinFeed::tick($network->refresh(), $fakeNodes);
    check('join feed: one Discord line for the minute', in_array('discord Players', $log, true), json_encode($log));
    check('join feed: and the join trigger with the names', in_array('command west say welcome Bob', $log, true) && in_array('command east say welcome Bob', $log, true), json_encode($log));
    $log = [];
    $fakeNodes->players = [['uuid' => 'u3', 'name' => 'Bob', 'shard' => 'west', 'ping' => 1, 'where' => null, 'staff' => false], $presenceNow[0]]; // Bob moved to another shard
    \Ginjer\Network\Services\Triggers\JoinFeed::tick($network, $fakeNodes);
    check('join feed: a player moving between shards is neither joining nor leaving', $log === [], json_encode($log));
    $fakeNodes->reachable = false;
    $fakeNodes->players = [];
    \Ginjer\Network\Services\Triggers\JoinFeed::tick($network, $fakeNodes);
    check('join feed: a minute Redis can\'t be read changes nothing', $log === [] && count(Cache::get("ginjer-network:feed:{$network->id}")) === 2);
    $network->update(['discord_webhook' => null, 'join_feed' => false]);
    \Ginjer\Network\Models\NetworkTrigger::where('network_id', $network->id)->delete();

    // backups raise events too
    \Ginjer\Network\Models\NetworkTrigger::create(['network_id' => $network->id, 'name' => 'Backup done', 'event' => 'backup.done', 'action' => 'command', 'payload' => 'say backup done', 'targets' => 'shards']);
    $network->update(['backup_before_risky' => false]);
    $log = [];
    $group = app(NetworkBackups::class)->take($network->refresh(), 'event test')['backup'];
    $group->refresh()->refreshStatus();
    check('triggers: a finished network backup raises backup.done', in_array('command west say backup done', $log, true) && $group->status === 'done', json_encode([$group->status, $log]));
    \Ginjer\Network\Models\NetworkTrigger::where('network_id', $network->id)->delete();

    // world folders
    $worlds = app(\Ginjer\Network\Services\Ops\WorldTools::class);
    $fs[$west->uuid]['world/level.dat'] = 'L';
    $fs[$west->uuid]['world/region/r.0.0.mca'] = 'R';
    $fs[$west->uuid]['world_nether/level.dat'] = 'N';
    $fs[$west->uuid]['world_nether/DIM-1/region/r.0.0.mca'] = 'NR';
    $fs[$west->uuid]['world_the_end/level.dat'] = 'E';
    $fs[$east->uuid]['world/level.dat'] = 'L';
    $found = $worlds->folders($network->refresh());
    check('worlds: the world folders on the shards, the Nether and End only where they are', collect($found['worlds']['world'])->sort()->values()->all() === ['east', 'west'] && $found['worlds']['world_nether'] === ['west'] && $found['worlds']['world_the_end'] === ['west'] && !isset($found['worlds']['plugins']), json_encode($found));
    $network->update(['backup_before_risky' => true]);
    $GLOBALS['backupsSucceed'] = false;
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\ResetWorldFolder($network->id, 'world_nether', ['west'], $user->id), 'handle']);
    check('worlds: a failed backup stops a reset before the server is touched', isset($fs[$west->uuid]['world_nether/level.dat']) && !collect($log)->contains(fn ($l) => str_contains($l, 'power west stop')), json_encode($log));
    $GLOBALS['backupsSucceed'] = true;
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\ResetWorldFolder($network->id, 'world', ['west', 'east'], $user->id), 'handle']);
    check('worlds: the sharded world is refused, nothing stopped', isset($fs[$west->uuid]['world/level.dat']) && !collect($log)->contains(fn ($l) => str_contains($l, ' stop')) && DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->contains(fn ($d) => str_contains($d, 'sharded world')));
    $network->update(['backup_before_risky' => false]);
    $log = [];
    app()->call([new \Ginjer\Network\Jobs\ResetWorldFolder($network->id, 'world_nether', ['west'], $user->id), 'handle']);
    $oldNether = collect(array_keys($fs[$west->uuid]))->first(fn ($k) => preg_match('#^world_nether\.old-\d{8}-\d{6}/level\.dat$#', $k));
    check('worlds: the Nether is set aside, not deleted: renamed with the time, the leader stopped and started again', $oldNether !== null && !isset($fs[$west->uuid]['world_nether/level.dat']) && isset($fs[$west->uuid][str_replace('level.dat', 'DIM-1/region/r.0.0.mca', $oldNether)])
        && array_search('power west stop', $log, true) < collect($log)->search(fn ($l) => str_starts_with($l, 'rename west world_nether -> world_nether.old-')) && $state[$west->uuid] === 'running' && isset($fs[$west->uuid]['world_the_end/level.dat']), json_encode($log));
    check('worlds: the other shards weren\'t stopped', !in_array('power east stop', $log, true) && $state[$east->uuid] === 'running');
    $found = $worlds->folders($network);
    $oldName = array_key_first($found['old']);
    check('worlds: the old copy is listed', $oldName !== null && str_starts_with($oldName, 'world_nether.old-') && $found['old'][$oldName] === ['west'] && !isset($found['worlds']['world_nether']));
    $worlds->rename($west, $oldName, 'world_nether');
    check('worlds: renaming it back restores the folder', isset($fs[$west->uuid]['world_nether/level.dat']) && $worlds->exists($west, 'world_nether') && !$worlds->exists($west, $oldName));
    $worlds->rename($west, 'world_nether', $oldName);
    $worlds->delete($west, $oldName);
    check('worlds: deleting an old copy removes everything in it', !collect(array_keys($fs[$west->uuid]))->contains(fn ($k) => str_starts_with($k, 'world_nether')));

    // refreshing the shards' copies of each other's land
    $payload = fn (string $data) => pack('N', strlen($data) + 1) . chr(2) . $data;
    $A = \Ginjer\Network\Services\Rebalance\Anvil::class;
    $network->update(['regions' => "- {server: west, min-x: -30000000, min-z: -30000000, max-x: 0, max-z: 30000000}\n- {server: east, min-x: 0, min-z: -30000000, max-x: 30000000, max-z: 30000000}\n- {server: north, min-x: 30000000, min-z: 0, max-x: 30000016, max-z: 16}\n", 'world' => 'world', 'world_refreshed_at' => null, 'backup_before_risky' => false]);
    // r.-1.0 holds west's land (chunk x -32..-1); r.0.0 holds east's (x 0..31)
    $fs[$west->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('west builds, new'), 'time' => 9]]);
    $fs[$east->uuid]['world/region/r.-1.0.mca'] = $A::write([20 => ['payload' => $payload('east\'s stale view of west'), 'time' => 1]]);
    $fs[$east->uuid]['world/region/r.0.0.mca'] = $A::write([5 => ['payload' => $payload('east builds, new'), 'time' => 9], 6 => ['payload' => $payload('east too'), 'time' => 9]]);
    $fs[$west->uuid]['world/region/r.0.0.mca'] = $A::write([5 => ['payload' => $payload('west\'s stale view of east'), 'time' => 1]]);
    $eastOwnBefore = $A::read($fs[$east->uuid]['world/region/r.0.0.mca']);
    $shardServers = ['west' => $west, 'east' => $east, 'north' => $north];
    $mover = app(\Ginjer\Network\Services\Rebalance\ChunkMover::class);
    $map = new \Ginjer\Network\Services\Rebalance\ShardMap(\Ginjer\Network\Services\RegionList::parse($network->regions));
    $GLOBALS['mtimes'] = [$west->uuid . ':world/region/r.-1.0.mca' => now()->subDay()->toIso8601String(), $west->uuid . ':world/region/r.0.0.mca' => now()->subDay()->toIso8601String(),
        $east->uuid . ':world/region/r.-1.0.mca' => now()->subDay()->toIso8601String(), $east->uuid . ':world/region/r.0.0.mca' => now()->subMinutes(30)->toIso8601String()];
    $plan = $mover->planRefresh($shardServers, 'world', $map, now()->subHours(2));
    check('refresh: only region files changed since the last refresh are looked at', $plan['looked'] === 1 && array_keys($plan['moves']) === ['west', 'north'] && array_keys($plan['moves']['west']) === ['r.0.0.mca'], json_encode([$plan['looked'], array_keys($plan['moves'])]));
    $GLOBALS['mtimes'] = [];
    $log = [];
    $state[$north->uuid] = 'offline';
    $state[$proxy->uuid] = 'running';
    app()->call([new \Ginjer\Network\Jobs\RefreshWorldCopies($network->id, $user->id, true), 'handle']);
    $westNow = $A::read($fs[$west->uuid]['world/region/r.0.0.mca']);
    $eastNow = $A::read($fs[$east->uuid]['world/region/r.-1.0.mca']);
    check('refresh: each shard gets the other\'s current land', $westNow[5]['payload'] === $payload('east builds, new') && ($westNow[6]['payload'] ?? '') === $payload('east too') && $eastNow[20]['payload'] === $payload('west builds, new'));
    check('refresh: a shard\'s own land is never overwritten', $A::read($fs[$east->uuid]['world/region/r.0.0.mca']) === $eastOwnBefore && $A::read($fs[$west->uuid]['world/region/r.-1.0.mca'])[20]['payload'] === $payload('west builds, new'));
    check('refresh: replaced files are kept, everything stopped first and started again, the time is recorded', isset($fs[$west->uuid]['world/region/r.0.0.mca.ginjer-old']) && array_search('power proxy stop', $log, true) < collect($log)->search(fn ($l) => str_starts_with($l, 'write ')) && $state[$west->uuid] === 'running' && $state[$proxy->uuid] === 'running' && $network->refresh()->world_refreshed_at !== null, json_encode($log));
    check('refresh: in the activity log', \Ginjer\Network\Models\NetworkEvent::where('network_id', $network->id)->where('kind', 'world')->where('title', 'World copies refreshed')->exists());
    $network->update(['backup_before_risky' => false, 'regions' => '']);

    // ---------------- Chunky and spark
    $tools = app(\Ginjer\Network\Services\Ops\ServerTools::class);
    check('tools: Chunky isn\'t there yet', $tools->findPlugin($west, 'chunky') === null);
    $file = $tools->installFromModrinth($west, 'chunky');
    check('tools: the newest Paper build is downloaded by Wings into plugins/', $file === 'Chunky-Bukkit-1.4.40.jar'
        && ($fs[$west->uuid]['plugins/Chunky-Bukkit-1.4.40.jar'] ?? '') === 'downloaded from https://cdn.modrinth.com/data/fALzjamp/versions/x/Chunky-Bukkit-1.4.40.jar');
    check('tools: then it\'s found', $tools->findPlugin($west, 'chunky') === 'Chunky-Bukkit-1.4.40.jar');
    [$shardName, $shardRegions] = \Ginjer\Network\Services\Ops\ServerTools::shardOf($west);
    check('tools: a shard knows its name for pre-generation', $shardName === 'west');
    check('tools: a server outside a network isn\'t a shard', \Ginjer\Network\Services\Ops\ServerTools::shardOf($redis) === [null, null]);

    $fs[$west->uuid]['logs/latest.log'] = "[10:00:00 INFO]: https://spark.lucko.me/OldProfile1\n";
    $before = DB::table('notifications')->where('notifiable_id', $user->id)->count();
    $fs[$west->uuid]['logs/latest.log'] .= "[10:01:05 INFO]: [⚡] Profiler stopped & upload complete!\n[10:01:05 INFO]: [⚡] https://spark.lucko.me/NewProfile2\n";
    app()->call([new \Ginjer\Network\Jobs\ProfileWithSpark($west->id, $user->id, 60, 'https://spark.lucko.me/OldProfile1'), 'handle']);
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->slice($before)->implode(' ');
    check('spark: the new profile link is sent, not the old one', str_contains($note, 'NewProfile2') && !str_contains($note, 'OldProfile1'), $note);
    $before = DB::table('notifications')->where('notifiable_id', $user->id)->count();
    app()->call([new \Ginjer\Network\Jobs\ProfileWithSpark($west->id, $user->id, 60, 'https://spark.lucko.me/NewProfile2'), 'handle']);
    $note = DB::table('notifications')->where('notifiable_id', $user->id)->get()->pluck('data')->slice($before)->implode(' ');
    check('spark: no new link is reported as a problem, not as the old link', str_contains($note, 'No spark profile link') && !str_contains($note, 'Open the profile'), $note);
} catch (Throwable $exception) {
    check('no exception', false, get_class($exception) . ': ' . $exception->getMessage() . ' @ ' . $exception->getFile() . ':' . $exception->getLine());
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
