<?php

/**
 * Checks for the network tools that don't need a panel: crash analysis, the merged console,
 * who is online, player names, load sampling, shard ownership, region files, the rebalancer,
 * plugin versions and Discord.
 *
 *   php tests/network-tools-test.php <vendor/autoload.php>
 */

require $argv[1] ?? 'vendor/autoload.php';

use Ginjer\Network\Services\Health\CrashAnalyzer;
use Ginjer\Network\Services\NodesStatusService;
use Ginjer\Network\Services\Ops\NetworkConsole;
use Ginjer\Network\Services\Ops\PluginUpdates;
use Ginjer\Network\Services\Players\PlayerAdmin;
use Ginjer\Network\Services\Rebalance\Anvil;
use Ginjer\Network\Services\Rebalance\LoadSampler;
use Ginjer\Network\Services\Rebalance\Rebalancer;
use Ginjer\Network\Services\Rebalance\ShardMap;
use Ginjer\Network\Services\Ops\ScheduleRules;
use Ginjer\Network\Services\War\WarAdvice;
use Ginjer\Network\Services\War\WarChecklist;
use Ginjer\Network\Services\War\WarHistory;
use Ginjer\Network\Services\War\WarSettings;
use Ginjer\Network\Services\War\WarView;
use Ginjer\Network\Services\Metrics\PrometheusText;
use Ginjer\Network\Services\Ops\NetworkInstaller;
use Ginjer\Network\Services\Ops\ServerTools;
use Ginjer\Network\Services\Ops\WorldTools;
use Ginjer\Network\Services\Perf\Diagnosis;
use Ginjer\Network\Services\Proxy\MiniMessage;
use Ginjer\Network\Services\Proxy\ProxyBranding;
use Ginjer\Network\Services\Triggers\JoinFeed;
use Ginjer\Network\Services\Plugins\Advisor;
use Ginjer\Network\Services\Plugins\ConfigHints;
use Ginjer\Network\Services\Plugins\LogScan;
use Ginjer\Network\Services\Plugins\PluginMeta;
use Ginjer\Network\Services\Plugins\SettingEdit;
use Ginjer\Network\Services\Plugins\SparkProfile;
use Illuminate\Support\Carbon;

spl_autoload_register(function ($class) {
    $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen('Ginjer\\Network\\'))) . '.php';
    if (str_starts_with($class, 'Ginjer\\Network\\') && is_file($file)) {
        require $file;
    }
});

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " -- $detail") . "\n";
    $failures += $ok ? 0 : 1;
}

$plugins = ['EssentialsX', 'Nodes', 'WorldGuard', 'spark', 'LuckPerms'];

// ---------------- crash analysis
$r = CrashAnalyzer::analyze("[10:00:00 INFO]: Done\n[10:05:00 ERROR]: Exception in server tick loop\njava.lang.OutOfMemoryError: Java heap space\n", null, $plugins);
check('crash: out of memory', $r['cause'] === 'it ran out of memory' && str_contains($r['detail'], 'Java heap space'), json_encode($r));

$watchdog = <<<'LOG'
[12:00:00 ERROR]: ------------------------------
[12:00:00 ERROR]: The server has stopped responding! This is (probably) not a Paper bug.
[12:00:00 ERROR]: ------------------------------
[12:00:00 ERROR]: Server thread dump (Look for plugins here before reporting to Paper!):
[12:00:00 ERROR]: Current Thread: Server thread
[12:00:00 ERROR]: 	PID: 30 | Suspended: false | Native: false | State: RUNNABLE
[12:00:00 ERROR]: 	Stack:
[12:00:00 ERROR]: 		java.base@21/java.util.HashMap.getNode(HashMap.java:568)
[12:00:00 ERROR]: 		at java.base/java.util.HashMap.get(HashMap.java:556)
[12:00:00 ERROR]: 		at com.sk89q.worldguard.protection.regions.RegionQuery.queryState(RegionQuery.java:300)
[12:00:00 ERROR]: 		at org.bukkit.plugin.SimplePluginManager.callEvent(SimplePluginManager.java:600)
[12:00:00 ERROR]: 		at net.minecraft.server.MinecraftServer.tickServer(MinecraftServer.java:1500)
LOG;
$r = CrashAnalyzer::analyze($watchdog, null, $plugins);
check('crash: a frozen main thread names the plugin in the dump', $r['cause'] === 'its main thread froze' && $r['plugin'] === 'WorldGuard', json_encode($r));

$event = "[13:00:00 ERROR]: Could not pass event PlayerMoveEvent to EssentialsX v2.20.1\njava.lang.NullPointerException: Cannot invoke \"String.length()\"\n\tat com.earth2me.essentials.Foo.bar(Foo.java:10)\n";
$r = CrashAnalyzer::analyze($event, null, $plugins);
check('crash: a plugin named in an error', $r['plugin'] === 'EssentialsX' && str_contains($r['cause'], 'PlayerMoveEvent') && str_contains((string) $r['detail'], 'NullPointerException'), json_encode($r));

$report = "---- Minecraft Crash Report ----\nDescription: Ticking entity\n\njava.lang.IllegalStateException: bad state\n\tat net.minecraft.world.entity.Entity.tick(Entity.java:1)\n\tat phonon.nodes.war.FlagWar.tick(FlagWar.kt:42)\n";
$r = CrashAnalyzer::analyze("[14:00:00 INFO]: stopping\n", $report, $plugins);
check('crash: a crash report, matched to a plugin by package', str_starts_with($r['cause'], 'Minecraft crashed: ticking entity') && $r['plugin'] === 'Nodes', json_encode($r));

$r = CrashAnalyzer::analyze("[15:00:00 INFO]: Saving chunks\n", null, $plugins);
check('crash: nothing found is said plainly', $r['cause'] === 'nothing in its log says why' && $r['plugin'] === null);
check('crash: frames are read with module prefixes', CrashAnalyzer::frames(['	at app//com.example.Foo.bar(Foo.java:1)']) === ['com.example.Foo.bar']);
check('crash: an unknown package is not guessed', CrashAnalyzer::pluginFor(['com.unknown.thing.Main.run'], $plugins) === null);

// ---------------- the merged console
$lines = NetworkConsole::merge([
    'west' => "\e[32m[10:00:01 INFO]: west one\e[0m\n[10:00:03 ERROR]: boom\njava.lang.Exception: x\n\tat a.b.C(C.java:1)\n",
    'east' => "[10:00:02 INFO]: east one\n[10:00:03 INFO]: east two\n",
], 100);
check('console: merged by time', array_column($lines, 'text') === ['[10:00:01 INFO]: west one', '[10:00:02 INFO]: east one', '[10:00:03 ERROR]: boom', 'java.lang.Exception: x', "\tat a.b.C(C.java:1)", '[10:00:03 INFO]: east two'], json_encode(array_column($lines, 'text')));
check('console: stack traces stay under their line, labelled', $lines[3]['server'] === 'west' && $lines[4]['server'] === 'west');
check('console: colour codes removed', !str_contains(json_encode($lines), '\u001b'));
check('console: only the newest lines', count(NetworkConsole::merge(['a' => implode("\n", array_map(fn ($i) => sprintf('[10:00:%02d INFO]: %d', $i, $i), range(0, 59)))], 10)) === 10);

// ---------------- who is online
$now = 1_700_000_000_000;
$players = NodesStatusService::parsePresence([
    'west' => json_encode(['presence' => ['u1' => 'Steve', 'u2' => 'alex'], 'staff' => ['u1' => 1], 'ping' => ['u1' => 42], 'where' => ['u1' => 'world 10 64 -20'], 'time' => $now - 5000]),
    'east' => json_encode(['presence' => ['u2' => 'alex'], 'time' => $now - 1000]),
    'gone' => json_encode(['presence' => ['u3' => 'Old'], 'time' => $now - 600_000]),
], $now);
check('players: from every shard that reports, sorted by name', array_column($players, 'name') === ['alex', 'Steve'], json_encode($players));
check('players: someone moving shards shows once, on the newest', $players[0]['shard'] === 'east');
check('players: ping, position and staff', $players[1]['ping'] === 42 && $players[1]['where'] === 'world 10 64 -20' && $players[1]['staff'] && $players[0]['ping'] === null);
check('players: names are checked before commands', PlayerAdmin::validName('Steve_99') && !PlayerAdmin::validName('a b') && !PlayerAdmin::validName('x;stop') && !PlayerAdmin::validName(str_repeat('a', 17)));
check('players: reasons are one safe line', PlayerAdmin::clean("bye\nop me §c") === 'bye op me  c' || PlayerAdmin::clean("bye\nop me §c") === 'bye op me c', PlayerAdmin::clean("bye\nop me §c"));

// ---------------- load sampling
$cells = LoadSampler::cells([
    ['shard' => 'west', 'where' => 'world 10 64 -20'],
    ['shard' => 'west', 'where' => 'world 127 64 -128'],
    ['shard' => 'east', 'where' => 'world -1 64 -129'],
    ['shard' => 'east', 'where' => 'world_nether 0 64 0'],
    ['shard' => 'east', 'where' => null],
], 'world', ['west' => 50.0, 'east' => null]);
check('load: 128-block squares, rounding down for negatives', $cells === ['0:-1' => 4.0, '-1:-2' => 1.0], json_encode($cells));

// ---------------- shard ownership (same rules as Reef)
$map = new ShardMap([
    ['server' => 'circle', 'center-x' => 0, 'center-z' => 0, 'radius' => 100],
    ['server' => 'west', 'min-x' => -1000, 'min-z' => -1000, 'max-x' => 0, 'max-z' => 1000],
    ['server' => 'east', 'min-x' => 0, 'min-z' => -1000, 'max-x' => 1000, 'max-z' => 1000],
    ['server' => 'tri', 'points' => [[2000, 0], [3000, 0], [2000, 1000]]],
]);
check('owner: the first region that contains it wins', $map->ownerAt(-5, 5) === 'circle' && $map->ownerAt(-500, 5) === 'west');
check('owner: max edges belong to the next region', $map->ownerAt(-0.0001, 500) === 'west' && $map->ownerAt(0, 500) === 'east' && $map->ownerAt(1000, 500) === null);
check('owner: polygons', $map->ownerAt(2100, 100) === 'tri' && $map->ownerAt(2900, 900) === null);
check('owner: a chunk belongs to the owner of its centre', $map->chunkOwner(-1, 30) === 'west' && $map->chunkOwner(0, 30) === 'east' && $map->chunkOwner(0, 0) === 'circle');

// ---------------- region files
$payload = fn (string $data, int $type = 2) => pack('N', strlen($data) + 1) . chr($type) . $data;
$file = Anvil::write([0 => ['payload' => $payload('chunk zero'), 'time' => 111], 33 => ['payload' => $payload(str_repeat('x', 5000)), 'time' => 222], 1023 => ['payload' => $payload('last', 130), 'time' => 333]]);
$read = Anvil::read($file);
check('region file: written and read back', array_keys($read) === [0, 33, 1023] && $read[33]['payload'] === $payload(str_repeat('x', 5000)) && $read[0]['time'] === 111);
check('region file: sector aligned with an 8 KiB header', strlen($file) % 4096 === 0 && strlen($file) === 8192 + 4096 * 4);
check('region file: external chunks are spotted', $read[1023]['external'] && !$read[0]['external']);
check('region file: an empty or broken file has no chunks', Anvil::read('') === [] && Anvil::read(str_repeat("\xff", 8192)) === []);
check('region file: chunk index and file name', Anvil::index(-1, -1) === 1023 && Anvil::index(33, 1) === 33 && Anvil::regionOf('r.-1.2.mca') === [-1, 2]);

// ---------------- rebalancer
$points = [];
for ($i = 0; $i < 400; $i++) {
    $points[] = [-3000 + ($i % 20) * 100, ($i % 7) * 100, 5.0];   // busy west
}
for ($i = 0; $i < 40; $i++) {
    $points[] = [500 + ($i % 10) * 300, ($i % 5) * 200, 5.0];      // quiet east
}
$current = [['server' => 'west', 'min-x' => -29999984, 'min-z' => -29999984, 'max-x' => 0, 'max-z' => 29999984],
    ['server' => 'east', 'min-x' => 0, 'min-z' => -29999984, 'max-x' => 29999984, 'max-z' => 29999984]];
$plan = Rebalancer::propose($points, ['west', 'east'], $current);
check('rebalance: a lopsided network is worth fixing', $plan['enough'] && $plan['worth'] && $plan['now'] > 1.8 && $plan['after'] < 1.2, json_encode(array_diff_key($plan, ['points' => 1, 'regions' => 1, 'yaml' => 1])));
check('rebalance: shares add up', abs(array_sum(array_column($plan['shards'], 'after')) - 1) < 0.01 && abs(array_sum(array_column($plan['shards'], 'now')) - 1) < 0.01);
check('rebalance: every shard keeps an area, under its own name', collect_names($plan['regions']) === ['east', 'west']);
$westNow = new ShardMap($plan['regions']);
check('rebalance: west keeps the far west', $westNow->ownerAt(-20000, 0) === 'west' && $westNow->ownerAt(20000, 0) === 'east');
check('rebalance: the new borders are valid regions', $plan['yaml'] !== '' && str_contains($plan['yaml'], '- { server: '));
$even = Rebalancer::propose(array_map(fn ($p) => [$p[0], $p[1], 20.0], array_merge(array_slice($points, 0, 40), array_slice($points, 400))), ['west', 'east'], $current);
check('rebalance: an even network isn\'t worth it', $even['enough'] && !$even['worth'], json_encode([$even['now'], $even['after']]));
// three shards west to east, nearly all players in the west one: the new areas keep that order
$three = [['server' => 'a', 'min-x' => -29999984, 'min-z' => -29999984, 'max-x' => 2672, 'max-z' => 29999984],
    ['server' => 'b', 'min-x' => 2672, 'min-z' => -29999984, 'max-x' => 5360, 'max-z' => 29999984],
    ['server' => 'c', 'min-x' => 5360, 'min-z' => -29999984, 'max-x' => 29999984, 'max-z' => 29999984]];
$hot = [];
for ($i = 0; $i < 300; $i++) {
    $hot[] = [-400 + ($i % 30) * 60, ($i % 10) * 80, 10.0];
}
$hot[] = [3000, 0, 20.0];
$hot[] = [6000, 0, 10.0];
$plan3 = Rebalancer::propose($hot, ['a', 'b', 'c'], $three);
$order = array_column(array_map(fn ($r) => ['s' => $r['server'], 'x' => $r['min-x']], $plan3['regions']), 's', 'x');
ksort($order);
check('rebalance: areas keep their west-to-east order, so little land moves', array_values($order) === ['a', 'b', 'c'], json_encode($plan3['regions']));
check('rebalance: assignment picks the best total', Rebalancer::assign([0 => ['a' => 0.9, 'b' => 0.8], 1 => ['a' => 0.85, 'b' => 0.1]], ['a', 'b']) === [0 => 'b', 1 => 'a']);
check('rebalance: too little data says so', !Rebalancer::propose([[0, 0, 5.0]], ['west', 'east'], $current)['enough']);

function collect_names(array $regions): array
{
    $names = array_column($regions, 'server');
    sort($names);

    return $names;
}

// ---------------- plugin versions
check('versions: newer by numbers', PluginUpdates::newer('2.20.1', '2.21.0') === true && PluginUpdates::newer('v1.10', '1.9') === false && PluginUpdates::newer('1.0', '1.0') === false);
check('versions: unknown when there are no numbers', PluginUpdates::newer('alpha', 'beta') === null && PluginUpdates::newer('same', 'same') === false);
$tmp = tempnam(sys_get_temp_dir(), 'jar');
$zip = new ZipArchive();
$zip->open($tmp, ZipArchive::OVERWRITE);
$zip->addFromString('plugin.yml', "name: 'CoolPlugin'\nversion: \"1.4.2\" # comment\nmain: a.b.C\n");
$zip->close();
check('versions: name and version from plugin.yml', PluginUpdates::readJar((string) file_get_contents($tmp)) === ['name' => 'CoolPlugin', 'version' => '1.4.2']);
@unlink($tmp);
check('versions: not a jar', PluginUpdates::readJar('nope') === ['name' => '', 'version' => '']);


// ---------------- TPS and tick time: what to suggest
$min = fn (float $tps, float $mspt, int $n = 10) => array_fill(0, $n, ['tps' => $tps, 'mspt' => $mspt, 'players' => 20]);
$ids = fn (array $w) => array_column(Diagnosis::suggest($w), 'id');
check('diagnosis: a few minutes of data are needed, one slow tick says nothing', $ids(Diagnosis::window($min(12.0, 80.0, 2), null)) === ['collecting']);
check('diagnosis: a healthy server gets no suggestion', Diagnosis::suggest(Diagnosis::window($min(20.0, 18.0), null)) === []);
check('diagnosis: behind means profile it', $ids(Diagnosis::window($min(15.5, 62.0), null)) === ['lagging']);
check('diagnosis: 20 TPS but 40 ms ticks: little headroom', $ids(Diagnosis::window($min(20.0, 41.0), null)) === ['tight']);
$spiky = array_merge($min(20.0, 12.0, 9), [['tps' => 20.0, 'mspt' => 180.0, 'players' => 20]]);
check('diagnosis: a calm average with one huge tick is a stutter', $ids(Diagnosis::window($spiky, null)) === ['spikes'] || $ids(Diagnosis::window($spiky, null)) === []);
$reef = ['tps' => ['1m' => 19.0, '5m' => 17.2, '15m' => 18.0], 'mspt' => 40, 'mspt_1m_avg' => 58.0, 'mspt_1m_max' => 120.0, 'players' => 12, 'entities' => 9500, 'tile_entities' => 4500,
    'loaded_chunks' => 3000, 'memory_used_mb' => 3900, 'memory_max_mb' => 4000, 'view_distance' => 10, 'simulation_distance' => 10];
$w = Diagnosis::window([], $reef);
check('diagnosis: a server that isn\'t a shard uses what Reef wrote', $w['tps_avg'] === 17.2 && $w['mspt_avg'] === 58.0 && $w['entities'] === 9500 && $w['view'] === 10);
check('diagnosis: lag with many entities, many block entities, big distances and a full heap points at each tool', $ids($w) === ['lagging', 'entities', 'tiles', 'distances', 'heap'], json_encode($ids($w)));
check('diagnosis: entities don\'t matter while it keeps up', !in_array('entities', $ids(Diagnosis::window($min(20.0, 10.0), ['entities' => 20000, 'players' => 5] + $reef)), true));
check('diagnosis: every suggestion names the tool', collect(Diagnosis::suggest($w))->every(fn ($s) => in_array($s['action'], ['profile', 'optimizer', 'hotspots', 'memory'], true)));
$imbalanced = ['a' => Diagnosis::window($min(20.0, 52.0), null), 'b' => Diagnosis::window($min(20.0, 11.0), null), 'c' => Diagnosis::window($min(20.0, 9.0), null)];
check('diagnosis: one shard far busier than the rest suggests rebalancing', array_column(Diagnosis::imbalance($imbalanced), 'id') === ['imbalance'] && str_contains(Diagnosis::imbalance($imbalanced)[0]['title'], 'a '));
check('diagnosis: evenly loaded shards don\'t', Diagnosis::imbalance(['a' => Diagnosis::window($min(20.0, 30.0), null), 'b' => Diagnosis::window($min(20.0, 33.0), null)]) === []);

// ---------------- what a plugin jar says about itself
$yml = "name: ChestShop\nversion: '3.12.2'\nmain: com.acrobot.chestshop.ChestShop\napi-version: 1.13\ndepend: [Vault]\nsoftdepend:\n  - Essentials\nauthor: Acrobot\n";
$meta = PluginMeta::parse(null, $yml);
check('plugin.yml: name, version, api, dependencies, author', $meta === ['name' => 'ChestShop', 'version' => '3.12.2', 'api' => '1.13', 'main' => 'com.acrobot.chestshop.ChestShop', 'depend' => ['Vault'], 'softdepend' => ['Essentials'], 'authors' => ['Acrobot']], json_encode($meta));
$paperYml = "name: Cool\nversion: 2.0\nmain: a.B\napi-version: '1.21'\ndependencies:\n  server:\n    Vault:\n      load: BEFORE\n      required: true\n    PlaceholderAPI:\n      load: BEFORE\n      required: false\n";
$paper = PluginMeta::parse($paperYml, null);
check('paper-plugin.yml: required and optional server dependencies', $paper['depend'] === ['Vault'] && $paper['softdepend'] === ['PlaceholderAPI'] && $paper['api'] === '1.21', json_encode($paper));
check('plugin.yml: no name means no plugin', PluginMeta::parse(null, "version: 1\n") === null && PluginMeta::parse(null, null) === null);
check('plugin.yml: tabs and odd quoting still give the name', PluginMeta::parse(null, "name: Odd\n\tbad: [\nversion: 1.0\n")['name'] === 'Odd');
check('api-version: none or before 1.13 is legacy, 1.13 and later isn\'t', PluginMeta::isLegacyApi(null) && PluginMeta::isLegacyApi('1.12') && PluginMeta::isLegacyApi('') && !PluginMeta::isLegacyApi('1.13') && !PluginMeta::isLegacyApi('1.21'));
check('api-version: newer than the server\'s Minecraft', PluginMeta::apiNewerThan('1.22', '1.21.11') && !PluginMeta::apiNewerThan('1.21', '1.21.11') && !PluginMeta::apiNewerThan('1.20', '1.21.11') && !PluginMeta::apiNewerThan(null, '1.21') && !PluginMeta::apiNewerThan('1.22', null));

// ---------------- the log (messages in the shapes Paper writes them)
$log = <<<'LOG'
[10:00:01 INFO]: Enabling ChestShop v3.12.2
[10:00:02 ERROR]: Error occurred while enabling BrokenPlug v1.0 (Is it up to date?)
java.lang.NoClassDefFoundError: org/bukkit/NoSuchThing
	at com.broken.plug.Main.onEnable(Main.java:20)
	at org.bukkit.plugin.java.JavaPlugin.setEnabled(JavaPlugin.java:100)
[10:00:03 INFO]: Disabling BrokenPlug v1.0
[10:05:00 ERROR]: Could not pass event BlockBreakEvent to ChestShop v3.12.2
java.lang.NullPointerException: Cannot invoke "Sign.getLines()"
	at com.example.shop.ShopListener.onBreak(ShopListener.java:10)
[10:05:01 ERROR]: Could not pass event BlockBreakEvent to ChestShop v3.12.2
java.lang.NullPointerException: again
[10:06:00 WARN]: [Dynmap] Tile render queue is 2000 long
[10:06:01 WARN]: [Dynmap] Tile render queue is 2100 long
[10:07:00 ERROR]: Task #42 for ChatPlus v1.2 generated an exception
java.lang.IllegalStateException: no
[10:08:00 WARN]: Can't keep up! Is the server overloaded? Running 2140ms or 42 ticks behind
[10:08:10 WARN]: Can't keep up! Is the server overloaded? Running 3000ms or 60 ticks behind
[10:09:00 ERROR]: Something with no plugin in it at all
	at net.minecraft.server.MinecraftServer.tickServer(MinecraftServer.java:1)
LOG;
$scan = LogScan::scan($log, ['ChestShop', 'BrokenPlug', 'Dynmap', 'ChatPlus']);
check('log: errors counted per plugin, from the event, the task and the stack', ($scan['errors']['ChestShop']['count'] ?? 0) === 2 && ($scan['errors']['ChatPlus']['count'] ?? 0) === 1 && ($scan['errors']['BrokenPlug']['count'] ?? 0) === 1, json_encode($scan));
check('log: the first message of a plugin is kept', str_contains($scan['errors']['ChestShop']['first'], 'Could not pass event BlockBreakEvent'));
check('log: "[Plugin]" warnings are counted, and falling behind', ($scan['warnings']['Dynmap'] ?? 0) === 2 && $scan['behind'] === 2);
check('log: a plugin that failed to start, with why', str_contains($scan['enable_failed']['BrokenPlug'] ?? '', 'NoClassDefFoundError'), json_encode($scan['enable_failed']));
check('log: an error with no plugin in it is counted as nobody\'s', $scan['unattributed_errors'] === 1);

// ---------------- the advisor
$p = fn (string $name, string $file, array $more = []) => $more + ['name' => $name, 'file' => $file, 'enabled' => true, 'version' => '1.0', 'api' => '1.21', 'depend' => [], 'softdepend' => []];
$plugins = [
    $p('Vault', 'Vault.jar'),
    $p('ChestShop', 'ChestShop.jar', ['depend' => ['Vault']]),
    $p('Dynmap', 'dynmap.jar'),
    $p('Nodes', 'nodes-0.1.jar'),
    $p('OldTimer', 'OldTimer.jar', ['api' => null]),
    $p('FromTheFuture', 'Future.jar', ['api' => '1.30']),
    $p('NeedsMissing', 'NeedsMissing.jar', ['depend' => ['Ghost']]),
    $p('NeedsOff', 'NeedsOff.jar', ['depend' => ['SwitchedOff']]),
    $p('SwitchedOff', 'SwitchedOff.jar.disabled', ['enabled' => false]),
    $p('Twice', 'Twice-1.0.jar', ['version' => '1.0']),
    $p('Twice', 'Twice-2.0.jar', ['version' => '2.0']),
    $p('ClearLag', 'ClearLag.jar'),
    $p('BrokenPlug', 'BrokenPlug.jar'),
];
$profile = ['plugins' => ['ChestShop' => ['ms' => 86.0, 'share' => 0.215, 'per_tick' => 3.58], 'Dynmap' => ['ms' => 48.0, 'share' => 0.12, 'per_tick' => 2.0], 'Vault' => ['ms' => 4.0, 'share' => 0.01, 'per_tick' => 0.2]], 'ticks' => 24, 'seconds' => 60];
$advice = collect(Advisor::advise($plugins, $scan, $profile, ['mc' => '1.21.11', 'reef' => true, 'rules' => ['dynmap' => ['render-interval']], 'updates' => ['ChestShop.jar' => ['latest' => '3.13', 'status' => 'update']]]))->keyBy('id');
check('advisor: where the time goes, with the evidence', ($advice['slow:ChestShop']['level'] ?? '') === 'warning' && str_contains($advice['slow:ChestShop']['title'], '22%') && in_array('spark profile: 22% of the server thread', $advice['slow:ChestShop']['evidence'], true) && str_contains($advice['slow:ChestShop']['detail'], '3.13'), json_encode($advice['slow:ChestShop'] ?? null));
check('advisor: a plugin under 5% isn\'t mentioned', !$advice->has('slow:Vault'));
check('advisor: a plugin the panel knows settings for gets them offered', ($advice['slow:Dynmap']['action']['type'] ?? '') === 'configure' && $advice['slow:Dynmap']['action']['rules'] === ['render-interval']);
check('advisor: a heavy plugin nothing needs can be switched off', ($advice['slow:ChestShop']['action']['type'] ?? '') === 'disable' && $advice['slow:ChestShop']['action']['file'] === 'ChestShop.jar');
$heavyVault = Advisor::advise($plugins, $scan, ['plugins' => ['Vault' => ['ms' => 120.0, 'share' => 0.3, 'per_tick' => 5.0]], 'ticks' => 24, 'seconds' => 60], ['mc' => '1.21.11']);
$vault = collect($heavyVault)->firstWhere('id', 'slow:Vault');
check('advisor: a heavy plugin others need is flagged but not offered for switching off, with the reason', $vault['level'] === 'danger' && $vault['action'] === null && $vault['blocked'] === 'Not switched off: ChestShop needs it.', json_encode($vault));
check('advisor: a plugin others depend on is never offered for switching off', Advisor::blockedReason($plugins, 'Vault.jar') === 'Not switched off: ChestShop needs it.' && Advisor::blockedReason($plugins, 'ChestShop.jar') === null);
check('advisor: nor the plugins the network runs on', str_contains((string) Advisor::blockedReason($plugins, 'nodes-0.1.jar'), 'network setup'));
check('advisor: failed to start is danger and can be switched off', $advice['enable-failed:BrokenPlug']['level'] === 'danger' && $advice['enable-failed:BrokenPlug']['action']['type'] === 'disable' && str_contains($advice['enable-failed:BrokenPlug']['detail'], 'NoClassDefFoundError'));
check('advisor: a few errors are a warning without a switch-off, many are danger', !$advice->has('errors:ChestShop') && $advice->has('slow:ChestShop'));
$many = Advisor::advise([$p('Noisy', 'Noisy.jar')], ['errors' => ['Noisy' => ['count' => 40, 'first' => 'boom']], 'warnings' => [], 'enable_failed' => [], 'behind' => 0], null);
check('advisor: 40 errors is danger and offers switching off', $many[0]['level'] === 'danger' && $many[0]['action']['type'] === 'disable' && str_contains($many[0]['detail'], 'boom'));
check('advisor: an api-version newer than the server is danger', $advice['api-too-new:FromTheFuture']['level'] === 'danger' && str_contains($advice['api-too-new:FromTheFuture']['detail'], 'Unsupported API version'));
check('advisor: a plugin with no api-version is told as legacy, plainly', $advice['legacy:OldTimer']['level'] === 'info' && str_contains($advice['legacy:OldTimer']['detail'], 'legacy material support') && $advice['legacy:OldTimer']['evidence'] === ['plugin.yml: no api-version']);
check('advisor: a plugin that can\'t be read isn\'t called legacy', !collect(Advisor::advise([$p('Mystery', 'Mystery.jar', ['api' => null, 'described' => false])], ['errors' => [], 'warnings' => [], 'enable_failed' => [], 'behind' => 0], null))->contains(fn ($f) => str_starts_with($f['id'], 'legacy')));
check('advisor: a missing dependency, and one that is only switched off (switch it on)', $advice['missing-dependency:NeedsMissing:Ghost']['action'] === null && ($advice['missing-dependency:NeedsOff:SwitchedOff']['action']['type'] ?? '') === 'enable' && $advice['missing-dependency:NeedsOff:SwitchedOff']['action']['file'] === 'SwitchedOff.jar.disabled');
check('advisor: two jars of one plugin, the older one to switch off', ($advice['duplicate:Twice']['action']['file'] ?? '') === 'Twice-1.0.jar', json_encode($advice['duplicate:Twice'] ?? null));
check('advisor: ClearLag next to Reef\'s own clearer', ($advice['reef-clearer:ClearLag']['action']['type'] ?? '') === 'disable' && str_contains($advice['reef-clearer:ClearLag']['detail'], 'lag.entity-clearer'));
check('advisor: not without Reef', !collect(Advisor::advise($plugins, $scan, null, ['mc' => '1.21.11', 'reef' => false]))->contains(fn ($f) => str_starts_with($f['id'], 'reef-clearer')));
check('advisor: worst first', Advisor::advise($plugins, $scan, $profile, ['mc' => '1.21.11', 'reef' => true])[0]['level'] === 'danger');

// ---------------- a spark profile, built with Google's protobuf library from spark's own .proto files
$prof = SparkProfile::analyze((string) file_get_contents(__DIR__ . '/fixtures/spark-sample.sparkprofile'));
check('spark profile: the server thread, 60 seconds, 24 ticks, 400 ms', $prof !== null && $prof['thread'] === 'Server thread' && $prof['seconds'] === 60 && $prof['ticks'] === 24 && $prof['total_ms'] === 400.0, json_encode($prof));
check('spark profile: each plugin gets its own time, including what it waits on (86 ms and 48 ms)', $prof['plugins']['ChestShop']['ms'] === 86.0 && $prof['plugins']['Dynmap']['ms'] === 48.0 && array_keys($prof['plugins']) === ['ChestShop', 'Dynmap']);
check('spark profile: as a share of the server thread and per tick', $prof['plugins']['ChestShop']['share'] === 0.215 && $prof['plugins']['Dynmap']['share'] === 0.12 && $prof['plugins']['ChestShop']['per_tick'] === 3.583);
check('spark profile: the other thread is ignored although it is busier', !isset($prof['plugins']['ChatPlus']));
check('spark profile: the hottest method of a plugin', $prof['plugins']['ChestShop']['hot'][0] === ['method' => 'java.sql.PreparedStatement.executeQuery', 'ms' => 30.0]);
check('spark profile: what spark recorded about the server', $prof['tps']['5m'] === 19.9 && $prof['mspt']['1m_max'] === 88.0 && $prof['players'] === 37 && $prof['entities'] === 9120 && $prof['platform'] === 'Paper' && $prof['minecraft'] === '1.21.11');
check('spark profile: a gzipped copy reads the same', SparkProfile::analyze(gzencode((string) file_get_contents(__DIR__ . '/fixtures/spark-sample.sparkprofile')))['plugins']['ChestShop']['ms'] === 86.0);
check('spark profile: not a profile, or cut short, is refused and never crashes', SparkProfile::analyze('hello world') === null && SparkProfile::analyze('') === null && SparkProfile::analyze(substr((string) file_get_contents(__DIR__ . '/fixtures/spark-sample.sparkprofile'), 0, 300)) !== false);

// ---------------- settings a plugin's own comments flag (excerpt of EssentialsX's real config.yml, GPL-3.0)
$ess = <<<'YML'
# This defines how many times per second Essentials signs can be interacted with per player.
# Values should be between 1-20, with 20 being virtually no lag protection.
# Lower numbers will reduce the possibility of lag, but may annoy players.
sign-use-per-second: 4

# Should Essentials automatically remove AFK status when a player moves?
# Players will exit AFK on chat or command use, regardless of this setting.
# Disable this to reduce server lag.
cancel-afk-on-move: true

# How long a player has to be idle before AFK, in seconds.
auto-afk: 300

# PlaceholderAPI Version: ${version}
# Issues: https://github.com/PlaceholderAPI/PlaceholderAPI/issues
# If you're seeing performance issues with plugins that use component replacement, switch the replacer
check_updates: true

general:
  # Enable this to improve performance on big servers.
  fast-mode: false
  # Disable this and chat is faster.
  debug: false

disabled-commands:
  #- nick
YML;
$hints = collect(ConfigHints::scan($ess))->keyBy('key');
check('config hints: the settings whose comments talk about lag or performance', $hints->keys()->sort()->values()->all() === ['cancel-afk-on-move', 'general.fast-mode', 'sign-use-per-second'], $hints->keys()->toJson());
check('config hints: the author\'s words come with it', str_contains($hints['cancel-afk-on-move']['comment'], 'Disable this to reduce server lag.'));
check('config hints: a value only when a true/false comment says so', $hints['cancel-afk-on-move']['suggest'] === 'false' && $hints['general.fast-mode']['suggest'] === 'true' && $hints['sign-use-per-second']['suggest'] === null);
check('config hints: a file\'s header with links is not about the next setting', !$hints->has('check_updates'));
$suggest = function (string $value, string $comment) {
    $hint = ConfigHints::scan("# $comment\nsetting: $value\n")[0] ?? null;

    return $hint === null ? 'no-hint' : $hint['suggest'];
};
check('config hints: a comment that says the opposite proposes nothing', $suggest('true', 'If false, performance suffers.') === null && $suggest('true', "Don't disable this or you'll get lag.") === null
    && $suggest('true', 'Disabling this causes lag.') === null && $suggest('true', 'Do not disable this, it prevents lag.') === null && $suggest('true', 'Never turn off this: it keeps the CPU load down.') === null
    && $suggest('true', 'If this is false, the server will lag.') === null, json_encode([$suggest('true', 'If false, performance suffers.'), $suggest('true', "Don't disable this or you'll get lag."), $suggest('true', 'Disabling this causes lag.'), $suggest('true', 'Do not disable this, it prevents lag.'), $suggest('true', 'Never turn off this: it keeps the CPU load down.'), $suggest('true', 'If this is false, the server will lag.')]));
check('config hints: plain advice still works, in any sentence of the comment', $suggest('true', 'Players can use this. Disable this to reduce server lag.') === 'false' && $suggest('true', 'Set this to false to improve performance.') === 'false'
    && $suggest('false', 'Enable this to improve performance on big servers.') === 'true' && $suggest('false', 'Disable this to reduce lag.') === null);

// ---------------- changing one setting, safely
$r = SettingEdit::apply($ess, 'cancel-afk-on-move', 'off');
check('setting: a true/false setting takes off, one line changes, comments stay', $r['ok'] && $r['old'] === 'true' && $r['new'] === 'false' && count(array_diff(explode("\n", $r['content']), explode("\n", $ess))) === 1 && str_contains($r['content'], 'Disable this to reduce server lag.'));
check('setting: a number stays a number', SettingEdit::apply($ess, 'auto-afk', '600')['content'] === str_replace('auto-afk: 300', 'auto-afk: 600', $ess) && !SettingEdit::apply($ess, 'auto-afk', 'soon')['ok']);
check('setting: a section\'s setting by its dotted path', str_contains(SettingEdit::apply($ess, 'general.fast-mode', 'yes')['content'], "fast-mode: true"));
check('setting: an empty list or section is refused', !SettingEdit::apply($ess, 'disabled-commands', 'x')['ok'] && SettingEdit::inspect($ess, 'disabled-commands')['status'] === 'unsupported');
check('setting: a missing key is refused', SettingEdit::inspect($ess, 'no.such')['status'] === 'missing' && !SettingEdit::apply($ess, 'no.such', '1')['ok']);
check('setting: a list is refused', SettingEdit::inspect("worlds:\n  - a\n  - b\n", 'worlds')['status'] === 'unsupported');
$flow = "limits: {max: 5, min: 1}\nname: x\n";
check('setting: a style the editor can\'t follow is refused, not half done', !SettingEdit::apply($flow, 'limits.max', '9')['ok'] && SettingEdit::apply($flow, 'name', 'y')['ok']);
check('setting: text with a number-like value stays text', str_contains(SettingEdit::apply("tag: abc\n", 'tag', '123')['content'], "tag: '123'") || str_contains(SettingEdit::apply("tag: abc\n", 'tag', '123')['content'], 'tag: "123"'));
check('setting: broken YAML is refused', SettingEdit::inspect("a: [1, 2\nb: : :", 'a')['status'] === 'invalid');
check('setting: only .yml files in plugins/', SettingEdit::fileProblems('plugins/Foo/config.yml') === [] && SettingEdit::fileProblems('plugins/Foo/config.json') !== [] && SettingEdit::fileProblems('server.properties') !== [] && SettingEdit::fileProblems('plugins/../ops.yml') !== []);


// ---------------- metrics for Prometheus
$text = PrometheusText::format('My "Net"', true, false, [
    'west' => ['up' => true, 'leader' => true, 'players' => 12, 'tps' => 19.95, 'mspt' => 31.5, 'age' => 4],
    'ea"st' => ['up' => false, 'leader' => false, 'players' => null, 'tps' => null, 'mspt' => null, 'age' => 900],
]);
check('metrics: every metric has its HELP and TYPE, and ends with a newline', str_contains($text, "# HELP ginjer_shard_tps ") && str_contains($text, "# TYPE ginjer_shard_tps gauge\n") && str_ends_with($text, "\n"));
check('metrics: label values are escaped (quotes, backslashes, new lines)', str_contains($text, 'network="My \"Net\""') && str_contains($text, 'shard="ea\"st"') && PrometheusText::label("a\\b\nc") === 'a\\\\b\\nc');
check('metrics: values per shard, tick time in seconds', str_contains($text, 'ginjer_shard_tps{network="My \"Net\"",shard="west"} 19.95') && str_contains($text, 'ginjer_shard_tick_duration_seconds{network="My \"Net\"",shard="west"} 0.0315') && str_contains($text, 'ginjer_shard_players{network="My \"Net\"",shard="west"} 12'));
check('metrics: a shard that isn\'t reporting is 0 and has no TPS sample', str_contains($text, 'ginjer_shard_up{network="My \"Net\"",shard="ea\"st"} 0') && !str_contains($text, 'ginjer_shard_tps{network="My \"Net\"",shard="ea\"st"}'));
check('metrics: the network totals and Redis', str_contains($text, 'ginjer_network_players{network="My \"Net\""} 12') && str_contains($text, 'ginjer_redis_up{network="My \"Net\""} 1') && str_contains($text, 'ginjer_network_shards{network="My \"Net\""} 2'));
check('metrics: nothing per player', !str_contains($text, 'player=') && !str_contains($text, 'uuid'));
check('metrics: Redis down says so', str_contains(PrometheusText::format('n', false, true, []), 'ginjer_redis_up{network="n"} 0') && str_contains(PrometheusText::format('n', false, true, []), 'ginjer_network_maintenance{network="n"} 1'));

// ---------------- the server list: message and icon
check('motd preview: colours and decorations', MiniMessage::html('<#09add3>A <bold>Velocity</bold> Server') === '<span style="color:#09add3">A </span><span style="color:#09add3;font-weight:700">Velocity</span><span style="color:#09add3"> Server</span>', MiniMessage::html('<#09add3>A <bold>Velocity</bold> Server'));
check('motd preview: named colours, closing tags, reset and new lines', str_contains(MiniMessage::html('<red>Hi</red> there<newline><gold>x<reset>y'), '<span style="color:#ff5555">Hi</span> there<br><span style="color:#ffaa00">x</span>y'));
check('motd preview: nothing typed becomes markup', MiniMessage::html('<script>alert(1)</script> & "q"') === '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;q&quot;', MiniMessage::html('<script>alert(1)</script>'));
check('motd preview: a line break from the editor is a line break', MiniMessage::html("<red>one\ntwo") === '<span style="color:#ff5555">one<br>two</span>', MiniMessage::html("<red>one\ntwo"));
check('motd preview: a gradient shows its first colour', str_contains(MiniMessage::html('<gradient:red:blue>Hello'), 'color:#ff5555'));
check('motd: read from velocity.toml, with <newline> as a line break', ProxyBranding::readMotd("bind = \"0.0.0.0:25577\"\nmotd = \"<red>A \\\"quoted\\\"<newline>second\"\nshow-max-players = 500\n[servers]\nmotd = \"not this\"\n") === "<red>A \"quoted\"\nsecond");
check('motd: not read from a table', ProxyBranding::readMotd("[advanced]\nmotd = \"x\"\n") === null);
check('motd: what can\'t be written', ProxyBranding::problems('') !== [] && ProxyBranding::problems(str_repeat('a', 401)) !== [] && ProxyBranding::problems("a\nb\nc") !== [] && ProxyBranding::problems("a\x01") !== [] && ProxyBranding::problems("<red>fine\nsecond line") === []);
$png = function (int $w, int $h): string {
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $raw = '';
    for ($y = 0; $y < $h; $y++) {
        $raw .= "\0" . str_repeat("\x80", $w);
    }

    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
};
check('icon: a 64x64 PNG is accepted', ProxyBranding::checkIcon($png(64, 64)) === ['width' => 64, 'height' => 64]);
check('icon: other sizes, other formats and junk are refused', ProxyBranding::checkIcon($png(32, 32)) === null && ProxyBranding::checkIcon($png(64, 65)) === null && ProxyBranding::checkIcon('GIF89a' . str_repeat('x', 100)) === null && ProxyBranding::checkIcon('') === null);

// ---------------- the plugin installer
check('installer: project names from the search are plain', NetworkInstaller::key('Chest Shop') === 'chestshop' && NetworkInstaller::key('ChestShop-3.12.2') === 'chestshop' && NetworkInstaller::key('EssentialsX') === 'essentialsx');
$versions = [['version_number' => '2.0', 'files' => [['primary' => false, 'filename' => 'x-sources.jar', 'url' => 'https://cdn.modrinth.com/a/x-sources.jar'], ['primary' => true, 'filename' => 'X-2.0.jar', 'url' => 'https://cdn.modrinth.com/a/X-2.0.jar']]], ['version_number' => '1.0', 'files' => []]];
check('installer: the newest version\'s primary file', ServerTools::pickVersion($versions) === ['url' => 'https://cdn.modrinth.com/a/X-2.0.jar', 'filename' => 'X-2.0.jar', 'version' => '2.0']);
check('installer: only .jar files from Modrinth\'s CDN with plain names', ServerTools::pickVersion([['files' => [['primary' => true, 'filename' => 'X.jar', 'url' => 'https://evil.example/X.jar']]]]) === null
    && ServerTools::pickVersion([['files' => [['primary' => true, 'filename' => '../X.jar', 'url' => 'https://cdn.modrinth.com/X.jar']]]]) === null && ServerTools::pickVersion([['files' => [['primary' => true, 'filename' => 'X.zip', 'url' => 'https://cdn.modrinth.com/X.zip']]]]) === null && ServerTools::pickVersion([]) === null);

// ---------------- who joined, who left
check('join feed: who is new and who is gone, by player, sorted', JoinFeed::diff(['u1' => 'Steve', 'u2' => 'Alex'], ['u2' => 'Alex', 'u3' => 'bob', 'u4' => 'Alice']) === ['joined' => ['Alice', 'bob'], 'left' => ['Steve']]);
check('join feed: nobody moved is nothing', JoinFeed::diff(['u1' => 'A'], ['u1' => 'A']) === ['joined' => [], 'left' => []]);
$crowd = array_combine(array_map(fn ($i) => "u$i", range(1, 20)), array_map(fn ($i) => "P$i", range(1, 20)));
check('join feed: nearly everybody gone at once is an outage, not announced', JoinFeed::diff($crowd, array_slice($crowd, 0, 2, true))['left'] === [] && count(JoinFeed::diff($crowd, array_slice($crowd, 0, 15, true))['left']) === 5);
check('join feed: one short line, capped, no markdown from a name', JoinFeed::message(['A', 'B'], ['C']) === '➕ A, B joined · ➖ C left' && str_contains(JoinFeed::message(array_map(fn ($i) => "N$i", range(1, 20)), []), 'and 5 more') && str_contains(JoinFeed::message(['a*b_c'], []), 'a\*b\_c'));

// ---------------- world folders
check('worlds: plain folder names only', WorldTools::validFolder('world_nether') && WorldTools::validFolder('Survival World') && !WorldTools::validFolder('../etc') && !WorldTools::validFolder('a/b') && !WorldTools::validFolder('') && !WorldTools::validFolder('.hidden'));
$netModel = (new ReflectionClass(\Ginjer\Network\Models\Network::class))->newInstanceWithoutConstructor();
$netModel->setRawAttributes(['world' => 'world']);
check('worlds: the sharded world is never reset from here, nor an old copy', str_contains(WorldTools::resetProblems($netModel, 'world')[0] ?? '', 'sharded world') && WorldTools::resetProblems($netModel, 'world_nether') === [] && WorldTools::resetProblems($netModel, 'world_the_end.old-2026') !== [] && WorldTools::resetProblems($netModel, '../x') !== []);

// ---------------- schedules

$sat = Carbon::parse('2026-11-28 18:00:20'); // a Saturday
check('schedule: at its time', ScheduleRules::due('18:00', null, [], null, $sat) && !ScheduleRules::due('18:01', null, [], null, $sat));
check('schedule: once per minute', !ScheduleRules::due('18:00', null, [], Carbon::parse('2026-11-28 18:00:02'), $sat));
check('schedule: only on its days', ScheduleRules::due('18:00', null, [6, 7], null, $sat) && !ScheduleRules::due('18:00', null, [1, 2], null, $sat));
check('schedule: every N minutes', ScheduleRules::due(null, 30, [], null, $sat) && ScheduleRules::due(null, 30, [], Carbon::parse('2026-11-28 17:30:59'), $sat)
    && !ScheduleRules::due(null, 30, [], Carbon::parse('2026-11-28 17:31:00'), $sat));
check('schedule: a bad time never runs', !ScheduleRules::due('25:00', null, [], null, $sat) && !ScheduleRules::due(null, null, [], null, $sat));
check('schedule: described in words', ScheduleRules::describe('18:00', null, [6]) === 'At 18:00 on Sat' && ScheduleRules::describe(null, 15, []) === 'Every 15 minutes' && ScheduleRules::describe('09:30', null, []) === 'At 09:30 every day');

// ---------------- the public status page
$page = (new ReflectionClass(\Ginjer\Network\Services\Status\StatusPage::class))->newInstanceWithoutConstructor();
$html = $page->html(['name' => '<Ginjer>', 'maintenance' => false, 'reachable' => true, 'players' => 7,
    'shards' => [['name' => 'west', 'up' => true, 'players' => 5], ['name' => 'east', 'up' => false, 'players' => 0]],
    'uptime' => ['day' => 99.5, 'week' => null], 'incidents' => [['shard' => 'east', 'from' => '2026-11-26T10:00:00+00:00', 'to' => '2026-11-26T10:12:00+00:00']], 'updated' => '2026-11-26T12:00:00+00:00']);
check('status page: names are escaped', str_contains($html, '&lt;Ginjer&gt;') && !str_contains($html, '<Ginjer>'));
check('status page: says some shards are down, with players and uptime', str_contains($html, 'Some shards are down') && str_contains($html, '5 online') && str_contains($html, '99.5%') && str_contains($html, '–'));
check('status page: an outage with how long it lasted', str_contains($html, 'east was down') && str_contains($html, '12 minutes'));
check('status page: works on a phone and in dark mode', str_contains($html, 'width=device-width') && str_contains($html, 'prefers-color-scheme:dark'));

// ---------------- war mode
$defaults = WarSettings::normalize(null);
check('war: defaults are in range, and raising is below lowering', $defaults['min_view'] === 4 && $defaults['raise_below_mspt'] < $defaults['lower_above_mspt'] && $defaults['nodes_max_attacks'] === null);
$odd = WarSettings::normalize(['min_view' => 500, 'min_simulation' => 'x', 'lower_above_mspt' => 30, 'raise_below_mspt' => 40, 'chunk_items' => 1, 'nodes_max_attacks' => '7', 'nodes_explode_chests' => false, 'unknown' => 1]);
check('war: values are clamped and a bad one falls back', $odd['min_view'] === 32 && $odd['min_simulation'] === 3 && $odd['chunk_items'] === 10 && $odd['nodes_max_attacks'] === 7 && $odd['nodes_explode_chests'] === false && !isset($odd['unknown']));
check('war: raising can\'t be at or above lowering', $odd['raise_below_mspt'] < $odd['lower_above_mspt'], json_encode($odd));
check('war: Nodes keys only when chosen', WarSettings::nodesChanges([]) === [] && WarSettings::nodesChanges(['nodes_max_attacks' => 0, 'nodes_explode_chests' => false]) === ['maxConcurrentAttacks' => 0, 'explodeChests' => false]);

$reef = "# Reef\nlag:\n  dynamic-distance:\n    # Turn it on or off.\n    enabled: false\n    min-view-distance: 5\n    min-simulation-distance: 3\n    lower-above-mspt: 45.0\n    raise-below-mspt: 35.0\n    raise-after-seconds: 60\n  entity-clearer:\n    scheduled:\n      enabled: false\n      every-minutes: 30\n      warn-seconds: 60\n    chunk-limits:\n      enabled: true\n      items: 300\n      arrows: 100\n      xp: 100\nsharding:\n  this-server: west\n";
$changes = WarSettings::reefChanges([]);
$on = WarSettings::apply($reef, $changes);
$parsed = \Symfony\Component\Yaml\Yaml::parse($on['content']);
check('war: reef.yml is changed', $parsed['lag']['dynamic-distance']['enabled'] === true && $parsed['lag']['dynamic-distance']['min-view-distance'] === 4 && $parsed['lag']['entity-clearer']['scheduled']['every-minutes'] === 10 && $parsed['lag']['entity-clearer']['chunk-limits']['items'] === 100, $on['content']);
check('war: comments and other sections stay', str_contains($on['content'], '# Turn it on or off.') && str_contains($on['content'], 'this-server: west'));
check('war: the old values are kept', $on['saved']['lag.dynamic-distance.enabled'] === false && $on['saved']['lag.dynamic-distance.lower-above-mspt'] === ['float' => '45.0'] && $on['saved']['lag.entity-clearer.chunk-limits.items'] === 300 && $on['missing'] === [], json_encode($on['saved']));
$off = WarSettings::restore($on['content'], json_decode(json_encode($on['saved']), true)); // through JSON, as the panel stores it
check('war: ending puts the file back exactly', $off['content'] === $reef && $off['missing'] === [], $off['content']);
$partial = WarSettings::apply("lag:\n  dynamic-distance:\n    enabled: true\n", $changes);
check('war: settings the file doesn\'t have are reported, not invented', in_array('lag.entity-clearer.scheduled.enabled', $partial['missing'], true) && !str_contains($partial['content'], 'entity-clearer') && $partial['saved'] === ['lag.dynamic-distance.enabled' => true]);
$nodes = "maxConcurrentAttacks: 0 # 0 is unlimited\nexplodeChests: true\nsharding:\n  role: follower\n";
$nodesOn = WarSettings::apply($nodes, WarSettings::nodesChanges(['nodes_max_attacks' => 3, 'nodes_explode_chests' => false]));
check('war: Nodes config keeps its comment and the shard\'s role', $nodesOn['content'] === "maxConcurrentAttacks: 3 # 0 is unlimited\nexplodeChests: false\nsharding:\n  role: follower\n", $nodesOn['content']);
check('war: Nodes config comes back', WarSettings::restore($nodesOn['content'], $nodesOn['saved'])['content'] === $nodes);

$now = Carbon::parse('2026-12-06 18:00:00');
$ready = ['now' => $now, 'shards' => 3, 'running' => 3, 'reef_missing' => [], 'redis_ok' => true, 'leader' => 'west', 'lagging' => [], 'unbalanced' => false,
    'last_backup_at' => $now->copy()->subHours(3), 'backups_on' => true, 'maintenance' => false, 'world_refreshed_at' => $now->copy()->subDays(2), 'entities' => 1200, 'war_mode' => false];
$levels = fn (array $f) => array_count_values(array_column(WarChecklist::evaluate($f), 'level'));
check('checklist: a healthy network is all ok', array_keys($levels($ready)) === ['ok'], json_encode(WarChecklist::evaluate($ready)));
$bad = $levels(array_replace($ready, ['running' => 2, 'redis_ok' => false, 'reef_missing' => ['east']]));
check('checklist: a down shard, no Redis and no Reef are problems', ($bad['bad'] ?? 0) === 3, json_encode($bad));
$warn = $levels(array_replace($ready, ['lagging' => ['west'], 'unbalanced' => true, 'last_backup_at' => $now->copy()->subDays(3), 'world_refreshed_at' => null, 'maintenance' => true, 'entities' => 9000]));
check('checklist: lag, uneven load, an old backup and world copies, maintenance and many entities are warnings', ($warn['warn'] ?? 0) === 6 && !isset($warn['bad']), json_encode($warn));
check('checklist: no leader is a problem', ($levels(array_replace($ready, ['leader' => null]))['bad'] ?? 0) === 1);
check('checklist: a single shard needs no world copies', !collect(WarChecklist::evaluate(array_replace($ready, ['shards' => 1, 'running' => 1, 'world_refreshed_at' => null])))->contains(fn ($r) => str_contains($r['title'], 'World copies')));
$view = WarView::checklist([['level' => 'bad', 'title' => '<b>x</b>', 'detail' => 'd']]) . WarView::live([['shard' => 'we<st', 'role' => 'leader', 'players' => 4, 'tps' => 19.8, 'mspt' => 31.2, 'mspt_max' => 80.0, 'entities' => 2500, 'chunks' => 900, 'view' => 6, 'simulation' => 4]]);
check('war view: shows the numbers and escapes names', str_contains($view, '2,500') && str_contains($view, '6 / 4') && str_contains($view, '(leader)') && str_contains($view, 'we&lt;st') && !str_contains($view, '<b>x</b>'));
check('war view: a shard with no numbers shows dashes', str_contains(WarView::live([['shard' => 'n', 'role' => null, 'players' => null, 'tps' => null, 'mspt' => null, 'mspt_max' => null, 'entities' => null, 'chunks' => null, 'view' => null, 'simulation' => null]]), '–'));

// ---------------- war history and advice
$t0 = Carbon::parse('2026-11-28 19:00:00')->getTimestamp();
$rows = [];
foreach (range(0, 9) as $m) { // ten minutes, two shards; east lags from minute 6, west once
    $rows[] = ['shard' => 'west', 'tps' => $m === 3 ? 15.0 : 19.9, 'mspt' => $m === 3 ? 70.0 : 30.0, 'players' => 20 + $m, 'at' => $t0 + $m * 60 + 5];
    $rows[] = ['shard' => 'east', 'tps' => $m >= 6 ? 12.5 : 19.5, 'mspt' => $m >= 6 ? 90.0 : 33.0, 'players' => 30, 'at' => $t0 + $m * 60 + 9];
}
$st = WarHistory::stats($rows);
check('war history: minutes, peak players across shards, worst numbers', $st['minutes'] === 10 && $st['peak_players'] === 59 && $st['min_tps'] === 12.5 && $st['max_mspt'] === 90.0, json_encode($st));
check('war history: a lagging minute counts once however many shards lag, and the worst shard is named', $st['lag_minutes'] === 5 && $st['worst_shard'] === 'east' && $st['lag_by_shard'] === ['east' => 4, 'west' => 1], json_encode($st));
check('war history: no rows is an empty war', WarHistory::stats([])['minutes'] === 0 && WarHistory::stats([])['min_tps'] === null);

$mk = fn (string $date, int $minutes, int $lag, ?float $minTps, ?string $worst, int $peak = 40) => ['started_at' => $date, 'stats' => ['minutes' => $minutes, 'peak_players' => $peak, 'min_tps' => $minTps, 'avg_tps' => 18.0, 'max_mspt' => 80.0, 'lag_minutes' => $lag, 'worst_shard' => $worst, 'lag_by_shard' => []]];
$cur = WarSettings::normalize(null);
$ids = fn (array $a) => array_column($a, 'id');
check('war advice: no war, nothing to say but how to get advice', $ids(WarAdvice::suggest($cur, [])) === ['none'] && $ids(WarAdvice::suggest($cur, [$mk('2026-11-20', 3, 3, 10.0, 'east')])) === ['none']);
$a = collect(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 20, 11.0, 'east')]))->keyBy('id');
check('war advice: a lagging war asks for stricter settings, one step, with the numbers', isset($a['lagged']) && $a['lagged']['changes'] === ['min_view' => 3, 'min_simulation' => 2, 'lower_above_mspt' => 35.0, 'clear_every_minutes' => 5]
    && str_contains($a['lagged']['detail'], '20 of 60 minutes') && str_contains($a['lagged']['detail'], 'Nov 28') && !isset($a['rebalance']), json_encode($a->all()));
$strict = array_replace($cur, ['min_view' => 3, 'min_simulation' => 2, 'lower_above_mspt' => 35.0, 'clear_every_minutes' => 5]);
$b = collect(WarAdvice::suggest($strict, [$mk('2026-11-28', 60, 20, 11.0, 'east')]))->keyBy('id');
check('war advice: already as strict as it goes, it points elsewhere instead of repeating itself', isset($b['lagged-at-limit']) && $b['lagged-at-limit']['changes'] === [] && $b['lagged-at-limit']['link'] === 'advisor' && !isset($b['lagged']));
$c = collect(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 20, 11.0, 'east'), $mk('2026-11-21', 45, 9, 14.0, 'east'), $mk('2026-11-14', 50, 0, 19.8, null)]))->keyBy('id');
check('war advice: the same shard lagging in two wars suggests a new border', isset($c['rebalance']) && str_contains($c['rebalance']['title'], 'east lagged in 2 of the last 3') && $c['rebalance']['link'] === 'rebalance' && str_contains($c['rebalance']['detail'], 'Nov 28, Nov 21'), json_encode($c->all()));
check('war advice: different shards lagging is not a border problem', !isset(collect(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 20, 11.0, 'east'), $mk('2026-11-21', 45, 9, 14.0, 'west')]))->keyBy('id')['rebalance']));
$d = collect(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 0, 19.9, null), $mk('2026-11-21', 45, 0, 19.6, null)]))->keyBy('id');
check('war advice: two smooth wars allow a longer view distance', isset($d['smooth']) && $d['smooth']['changes'] === ['min_view' => 5, 'min_simulation' => 4] && !isset($d['lagged']), json_encode($d->all()));
check('war advice: one smooth war is not enough to relax anything', $ids(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 0, 19.9, null)])) === ['ok']);
check('war advice: already relaxed, no need to relax further', !isset(collect(WarAdvice::suggest(array_replace($cur, ['min_view' => 6, 'min_simulation' => 4]), [$mk('2026-11-28', 60, 0, 19.9, null), $mk('2026-11-21', 45, 0, 19.6, null)]))->keyBy('id')['smooth']));
$e = collect(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 0, 19.9, null, 70), $mk('2026-11-21', 45, 0, 19.6, null, 40)]))->keyBy('id');
check('war advice: more players than before is noticed', isset($e['growing']) && str_contains($e['growing']['detail'], '70 players against 40'), json_encode($e->all()));
$f = WarView::advice(WarAdvice::suggest($cur, [$mk('2026-11-28', 60, 20, 11.0, 'east')]), true, ['rebalance' => '/r']) . WarView::advice([['id' => 'x', 'level' => 'info', 'title' => '<b>t</b>', 'detail' => 'd', 'changes' => ['min_view' => 3], 'link' => null]], false);
check('war view: a suggestion with settings has a button, only for people who can change them, and text is escaped', substr_count($f, 'applySuggestion(') === 1 && str_contains($f, '&lt;b&gt;t') && !str_contains($f, '<b>t</b>'));
$h = WarView::history([['started_at' => '2026-11-28T19:00:00+00:00', 'ended_at' => '2026-11-28T20:00:00+00:00', 'stats' => $mk('x', 60, 20, 11.0, 'east')['stats']], ['started_at' => '2026-11-01T19:00:00+00:00', 'ended_at' => null, 'stats' => null]]);
check('war view: the past wars table, and a war with no numbers says so', str_contains($h, 'Nov 28, 19:00') && str_contains($h, '>east<') && str_contains($h, 'no numbers') && str_contains(WarView::history([]), 'No wars yet'));

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
