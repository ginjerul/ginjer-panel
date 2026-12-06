<?php

namespace Ginjer\Network\Services\Plugins;

/**
 * Looks at a server's plugins and says what to do about them: switch one off, update it, change
 * its settings. Every finding carries the evidence it rests on (a profile share, a log line, a
 * line of the plugin's own plugin.yml), and the advisor never claims more than that: there is no
 * list of "bad plugins" in here, only things that can be pointed at.
 *
 * Disabling is only ever offered when nothing else depends on the plugin, and never for the
 * plugins this panel's network needs (Nodes, GinjerMap, spark, Reef). It's the same reversible
 * switch as the Plugins page: the jar is renamed to .disabled.
 *
 * Pure: plain arrays in, plain arrays out.
 */
final class Advisor
{
    /** Plugins the network depends on, or the tools used to look into problems. */
    public const PROTECTED = '/^(nodes|ginjermap|spark|reef)/i';

    /** Share of the server thread's time. */
    public const SHARE_NOTABLE = 0.05;

    public const SHARE_HEAVY = 0.10;

    public const SHARE_SEVERE = 0.25;

    public const ERRORS_NOTABLE = 5;

    public const ERRORS_SEVERE = 25;

    private const LEVELS = ['danger' => 3, 'warning' => 2, 'info' => 1];

    /**
     * Why a plugin must not be switched off, or null when it can be: part of the network setup, or
     * needed (hard dependency) by another plugin that's on.
     *
     * @param  list<array{name: string, file: string, enabled: bool, depend: list<string>}>  $plugins
     */
    public static function blockedReason(array $plugins, string $file): ?string
    {
        $target = collect($plugins)->firstWhere('file', $file);
        if ($target === null) {
            return null;
        }
        if (preg_match(self::PROTECTED, $target['name'])) {
            return 'This plugin is part of the network setup, so it isn\'t switched off from here.';
        }
        $needed = [];
        foreach ($plugins as $p) {
            if ($p['enabled'] && $p['file'] !== $file && in_array(strtolower($target['name']), array_map('strtolower', $p['depend']), true)) {
                $needed[] = $p['name'];
            }
        }

        $needed = array_values(array_unique($needed));

        return $needed === [] ? null : 'Not switched off: ' . implode(', ', $needed) . (count($needed) === 1 ? ' needs' : ' need') . ' it.';
    }

    /**
     * @param  list<array{name: string, file: string, enabled: bool, version: string, api: ?string, depend: list<string>, softdepend: list<string>, described?: bool}>  $plugins
     * @param  array{errors: array<string, array{count: int, first: string}>, warnings: array<string, int>, enable_failed: array<string, string>, behind: int}  $log
     * @param  array{plugins: array<string, array{ms: float, share: float, per_tick: ?float}>, ticks: int, seconds: int}|null  $profile
     * @param  array{mc?: ?string, reef?: bool, updates?: array<string, array{latest: ?string, status: string}>, rules?: array<string, list<string>>}  $ctx
     * @return list<array{id: string, plugin: string, level: string, kind: string, title: string, detail: string, evidence: list<string>, impact: float,
     *                    action: ?array{type: string, file: string, plugin: string, rules?: list<string>}, disable: ?array{type: string, file: string, plugin: string}, blocked: ?string}>
     */
    public static function advise(array $plugins, array $log, ?array $profile, array $ctx = []): array
    {
        $enabled = array_values(array_filter($plugins, fn ($p) => $p['enabled']));
        $byLower = [];
        foreach ($plugins as $p) {
            $byLower[strtolower($p['name'])][] = $p;
        }
        $enabledNames = array_map(fn ($p) => strtolower($p['name']), $enabled);
        $updates = $ctx['updates'] ?? [];
        $rules = $ctx['rules'] ?? [];

        // who depends on whom (hard dependencies of enabled plugins)
        $dependents = [];
        foreach ($enabled as $p) {
            foreach ($p['depend'] as $dep) {
                $dependents[strtolower($dep)][] = $p['name'];
            }
        }

        $findings = [];
        $allPlugins = $plugins;
        $add = function (string $id, array $plugin, string $level, string $kind, string $title, string $detail, array $evidence, float $impact, bool $offerDisable = false, ?array $action = null) use (&$findings, $allPlugins) {
            $blocked = null;
            $disable = null;
            if ($offerDisable) {
                $blocked = self::blockedReason($allPlugins, $plugin['file']);
                if ($blocked === null) {
                    $disable = ['type' => 'disable', 'file' => $plugin['file'], 'plugin' => $plugin['name']];
                }
            }
            // the first thing to try (change its settings, switch a needed plugin on) comes before switching off
            $findings[] = ['id' => $id, 'plugin' => $plugin['name'], 'level' => $level, 'kind' => $kind, 'title' => $title, 'detail' => $detail,
                'evidence' => $evidence, 'impact' => $impact, 'action' => $action ?? $disable, 'disable' => $disable, 'blocked' => $blocked];
        };
        $updateNote = fn (array $p) => isset($updates[$p['file']]) && $updates[$p['file']]['status'] === 'update'
            ? " A newer version is available ({$updates[$p['file']]['latest']}): the Plugin updates page installs it." : '';

        // ---- two jars for one plugin
        foreach ($byLower as $list) {
            $on = array_values(array_filter($list, fn ($p) => $p['enabled']));
            if (count($on) > 1) {
                usort($on, fn ($a, $b) => version_compare(preg_replace('/[^0-9.]/', '', $a['version']) ?: '0', preg_replace('/[^0-9.]/', '', $b['version']) ?: '0'));
                $files = implode(', ', array_column($on, 'file'));
                $add("duplicate:{$on[0]['name']}", $on[0], 'warning', 'disable', "{$on[0]['name']} is installed twice",
                    "{$files} all declare the plugin \"{$on[0]['name']}\". Plugin names must be unique, so only one of them can load, and which one it is isn't something to leave to chance. Switch off the older one.",
                    ["{$files}: same name in plugin.yml"], 40, true);
            }
        }

        foreach ($enabled as $p) {
            $name = $p['name'];

            // ---- needs something that isn't there
            foreach ($p['depend'] as $dep) {
                if (!in_array(strtolower($dep), $enabledNames, true)) {
                    $off = array_values(array_filter($byLower[strtolower($dep)] ?? [], fn ($q) => !$q['enabled']));
                    $add("missing-dependency:$name:$dep", $p, 'danger', $off !== [] ? 'enable' : 'info', "$name can't load: it needs $dep",
                        $off !== [] ? "$dep is installed but switched off. Switch it back on, or switch $name off too." : "$name lists $dep as a required plugin and the server doesn't have it. Install $dep, or remove $name.",
                        ["plugin.yml of {$p['file']}: depend: $dep"], 90, false,
                        $off !== [] ? ['type' => 'enable', 'file' => $off[0]['file'], 'plugin' => $dep] : null);
                }
            }

            // ---- the plugin's API is newer than this server
            if (PluginMeta::apiNewerThan($p['api'], $ctx['mc'] ?? null)) {
                $add("api-too-new:$name", $p, 'danger', 'disable', "$name is made for a newer Minecraft",
                    "Its plugin.yml says api-version {$p['api']}, newer than this server ({$ctx['mc']}). Paper refuses to load it (\"Unsupported API version\"). Update the server or use an older release of the plugin.",
                    ["api-version: {$p['api']}", "server: {$ctx['mc']}"], 85, true);
            } elseif (($p['described'] ?? true) && PluginMeta::isLegacyApi($p['api'])) {
                $add("legacy:$name", $p, 'info', 'update', "$name is written for old Minecraft versions",
                    'Its plugin.yml has ' . ($p['api'] === null ? 'no api-version' : "api-version {$p['api']}") . ', so Paper loads its legacy material support for it (the server logs "Legacy plugin ... does not specify an api-version"). That costs memory and startup time on every start. Look for a current version of the plugin.' . $updateNote($p),
                    [$p['api'] === null ? 'plugin.yml: no api-version' : "api-version: {$p['api']}"], 10);
            }

            // ---- failed to start
            if (isset($log['enable_failed'][$name])) {
                $add("enable-failed:$name", $p, 'danger', 'disable', "$name failed to start",
                    "Paper logged \"Error occurred while enabling $name\" and switched it off for this run: {$log['enable_failed'][$name]}. It does nothing now. Update it, or switch it off for good so it stops trying." . $updateNote($p),
                    ['latest.log: Error occurred while enabling ' . $name, $log['enable_failed'][$name]], 80, true);
            }

            // ---- errors in the log
            $errors = $log['errors'][$name]['count'] ?? 0;
            if ($errors >= self::ERRORS_NOTABLE && !isset($log['enable_failed'][$name])) {
                $severe = $errors >= self::ERRORS_SEVERE;
                $add("errors:$name", $p, $severe ? 'danger' : 'warning', 'update', "$name logged $errors errors",
                    "Errors cost more than the line they print: each one builds a stack trace, and a failing handler runs again on every event. First one: " . ($log['errors'][$name]['first'] ?? '') . $updateNote($p)
                    . ($severe ? ' If you can live without it, switching it off stops them.' : ''),
                    ["latest.log: $errors errors attributed to $name"], 30 + min(30, $errors / 5), $severe);
            }

            // ---- where the tick time goes
            $share = $profile['plugins'][$name]['share'] ?? null;
            if ($share !== null && $share >= self::SHARE_NOTABLE) {
                $perTick = $profile['plugins'][$name]['per_tick'] ?? null;
                $level = $share >= self::SHARE_SEVERE ? 'danger' : ($share >= self::SHARE_HEAVY ? 'warning' : 'info');
                $pct = round($share * 100);
                $configure = $rules[strtolower($name)] ?? [];
                $add("slow:$name", $p, $level, $configure !== [] ? 'configure' : 'update', "$name takes $pct% of the tick",
                    "In a {$profile['seconds']}-second profile, $name was on the server thread for $pct% of the time" . ($perTick !== null ? ', about ' . number_format($perTick, 1) . ' ms of every 50 ms tick' : '') . '. '
                    . ($configure !== [] ? 'The panel knows settings of ' . $name . ' that reduce this: apply them below. ' : 'The profile\'s call tree (open it in spark) shows which of its features is responsible; turning that feature down in its config is better than removing the plugin. ')
                    . trim($updateNote($p)),
                    ["spark profile: $pct% of the server thread", $perTick !== null ? number_format($perTick, 2) . ' ms per tick' : 'time per tick unknown'], $share * 100, $share >= self::SHARE_HEAVY,
                    $configure !== [] ? ['type' => 'configure', 'file' => $p['file'], 'plugin' => $name, 'rules' => $configure] : null);
            }

            // ---- overlaps with something Reef does itself
            if (($ctx['reef'] ?? false) && preg_match('/^clear-?lagg?$/i', $name)) {
                $add("reef-clearer:$name", $p, 'info', 'disable', "$name overlaps Reef's own clearer",
                    'Reef already removes dropped items, arrows and experience orbs on a schedule and caps them per chunk (lag.entity-clearer in reef.yml, the limits are on by default). If that\'s what you use ' . $name . ' for, it can go. It can also remove mobs, which players\' farms rely on, so check its config first.',
                    ['reef.yml: lag.entity-clearer'], 15, true);
            }
        }

        usort($findings, fn ($a, $b) => [self::LEVELS[$b['level']], $b['impact']] <=> [self::LEVELS[$a['level']], $a['impact']]);

        return $findings;
    }
}
