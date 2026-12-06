<?php

namespace Ginjer\Network\Services\War;

use Carbon\CarbonInterface;

/**
 * The things worth checking before a war starts, as a list of ok / warning / problem. Pure: the
 * facts are gathered elsewhere, so this can be tested without a panel.
 */
final class WarChecklist
{
    public const BACKUP_HOURS = 24;

    public const WORLD_REFRESH_DAYS = 7;

    /**
     * @param  array{now: CarbonInterface, shards: int, running: int, reef_missing: list<string>, redis_ok: bool, leader: ?string, lagging: list<string>, unbalanced: bool, last_backup_at: ?CarbonInterface, backups_on: bool, maintenance: bool, world_refreshed_at: ?CarbonInterface, entities: ?int, war_mode: bool}  $f
     * @return list<array{level: 'ok'|'warn'|'bad', title: string, detail: string}>
     */
    public static function evaluate(array $f): array
    {
        $rows = [];
        $add = function (string $level, string $title, string $detail) use (&$rows) {
            $rows[] = ['level' => $level, 'title' => $title, 'detail' => $detail];
        };

        $f['running'] >= $f['shards'] && $f['shards'] > 0
            ? $add('ok', 'Every shard is running', "{$f['running']} of {$f['shards']}")
            : $add('bad', 'Not every shard is running', "{$f['running']} of {$f['shards']} are up. Players near a down shard's land can't play there.");

        if (!$f['redis_ok']) {
            $add('bad', 'Redis can\'t be reached', 'Shards share the war state through Redis; without it attacks and captures can\'t reach every shard.');
        } elseif ($f['leader'] === null) {
            $add('bad', 'No leader shard', 'Nodes runs the war on the leader. Start the leader shard first.');
        } else {
            $add('ok', 'Redis is up and ' . $f['leader'] . ' is the leader', 'The war runs there.');
        }

        $f['reef_missing'] === []
            ? $add('ok', 'Reef\'s lag settings can be changed everywhere', 'Every shard has reef.yml.')
            : $add('bad', 'Not running Reef', implode(', ', $f['reef_missing']) . ': no reef.yml, so war mode can\'t lower view distance or clear entities there.');

        $f['lagging'] === []
            ? $add('ok', 'No shard is lagging now', 'TPS and tick time are fine.')
            : $add('warn', 'Already lagging', implode(', ', $f['lagging']) . ' is struggling before the war has started. Look at Performance, or move a border with Rebalance.');

        $f['unbalanced']
            ? $add('warn', 'The load is uneven', 'One shard carries much more than the others. Rebalance shards moves a border so a battle at the busy one has help.')
            : $add('ok', 'The load is even', 'No shard stands out.');

        if (!$f['backups_on'] && $f['last_backup_at'] === null) {
            $add('warn', 'No network backup yet', 'A war can wreck builds. Take one first (Backups on the network).');
        } elseif ($f['last_backup_at'] === null || $f['last_backup_at']->lt($f['now']->copy()->subHours(self::BACKUP_HOURS))) {
            $add('warn', 'The last backup is old', ($f['last_backup_at'] ? 'It was ' . $f['last_backup_at']->diffForHumans($f['now'], CarbonInterface::DIFF_RELATIVE_TO_NOW) . '. ' : '') . 'Starting war mode takes a safety backup first if that is turned on.');
        } else {
            $add('ok', 'Backed up recently', $f['last_backup_at']->diffForHumans($f['now'], CarbonInterface::DIFF_RELATIVE_TO_NOW));
        }

        if ($f['shards'] > 1) {
            $f['world_refreshed_at'] !== null && $f['world_refreshed_at']->gte($f['now']->copy()->subDays(self::WORLD_REFRESH_DAYS))
                ? $add('ok', 'World copies are fresh', 'Refreshed ' . $f['world_refreshed_at']->diffForHumans($f['now'], CarbonInterface::DIFF_RELATIVE_TO_NOW) . '.')
                : $add('warn', 'World copies are old', 'Across a border a shard shows terrain from when its copy was made, so a battle at a border can look wrong. Refresh the shards\' copies (Worlds) before the war.');
        }

        if ($f['maintenance']) {
            $add('warn', 'Maintenance mode is on', 'Only allowed players can join. End it before the war.');
        }
        if ($f['entities'] !== null) {
            $f['entities'] > 6000
                ? $add('warn', 'A lot of entities', number_format($f['entities']) . ' loaded. War mode clears dropped items, arrows and xp orbs on start; mob farms are left alone.')
                : $add('ok', 'Entity count is fine', number_format($f['entities']) . ' loaded.');
        }
        if ($f['war_mode']) {
            $add('ok', 'War mode is already on', 'Ending it puts every setting back.');
        }

        return $rows;
    }
}
