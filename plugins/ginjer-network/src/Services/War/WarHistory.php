<?php

namespace Ginjer\Network\Services\War;

use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkWar;
use Ginjer\Network\Models\ShardMetric;
use Ginjer\Network\Services\Perf\Diagnosis;

/**
 * What happened while war mode was on, kept after the panel's per-minute rows are gone (they are
 * kept for a week). Only wars run with war mode are known: the panel can't see a war that Nodes
 * ran without it.
 */
final class WarHistory
{
    /** A war shorter than this says nothing about lag. */
    public const MIN_MINUTES = 5;

    public static function begin(Network $network, array $settings): void
    {
        NetworkWar::where('network_id', $network->id)->whereNull('ended_at')->delete(); // a start that never ended
        NetworkWar::create(['network_id' => $network->id, 'started_at' => now(), 'settings' => $settings]);
    }

    public static function finish(Network $network): ?NetworkWar
    {
        $war = NetworkWar::where('network_id', $network->id)->whereNull('ended_at')->latest('started_at')->first();
        if ($war === null) {
            return null; // war mode was started before the history existed
        }
        $rows = ShardMetric::where('network_id', $network->id)->where('recorded_at', '>=', $war->started_at)->where('recorded_at', '<=', now())
            ->get(['shard', 'tps', 'mspt', 'players', 'recorded_at'])->map(fn ($m) => [
                'shard' => $m->shard, 'tps' => $m->tps, 'mspt' => $m->mspt, 'players' => $m->players, 'at' => $m->recorded_at->getTimestamp(),
            ])->all();
        $war->update(['ended_at' => now(), 'stats' => self::stats($rows)]);

        return $war;
    }

    /** @return list<NetworkWar> newest first, only wars that ended with numbers */
    public static function recent(Network $network, int $limit = 10): array
    {
        return NetworkWar::where('network_id', $network->id)->whereNotNull('ended_at')->latest('started_at')->limit($limit)->get()->all();
    }

    /**
     * The numbers of a war from the per-minute rows of its shards.
     *
     * @param  list<array{shard: string, tps: ?float, mspt: ?float, players: ?int, at: int}>  $rows
     * @return array{minutes: int, peak_players: int, min_tps: ?float, avg_tps: ?float, max_mspt: ?float, lag_minutes: int, worst_shard: ?string, lag_by_shard: array<string, int>}
     */
    public static function stats(array $rows): array
    {
        $byMinute = [];
        $tps = [];
        $lagByShard = [];
        $maxMspt = null;
        foreach ($rows as $r) {
            $minute = intdiv($r['at'], 60);
            $byMinute[$minute]['players'] = ($byMinute[$minute]['players'] ?? 0) + (int) ($r['players'] ?? 0);
            $lagging = ($r['tps'] !== null && $r['tps'] < Diagnosis::LAG_TPS) || ($r['mspt'] !== null && $r['mspt'] > Diagnosis::LAG_MSPT);
            if ($lagging) {
                $byMinute[$minute]['lag'] = true;
                $lagByShard[$r['shard']] = ($lagByShard[$r['shard']] ?? 0) + 1;
            }
            if ($r['tps'] !== null) {
                $tps[] = (float) $r['tps'];
            }
            if ($r['mspt'] !== null) {
                $maxMspt = max($maxMspt ?? 0.0, (float) $r['mspt']);
            }
        }
        arsort($lagByShard);

        return [
            'minutes' => count($byMinute),
            'peak_players' => $byMinute === [] ? 0 : max(array_column($byMinute, 'players')),
            'min_tps' => $tps === [] ? null : round(min($tps), 1),
            'avg_tps' => $tps === [] ? null : round(array_sum($tps) / count($tps), 1),
            'max_mspt' => $maxMspt === null ? null : round($maxMspt, 1),
            'lag_minutes' => count(array_filter($byMinute, fn ($m) => $m['lag'] ?? false)),
            'worst_shard' => $lagByShard === [] ? null : array_key_first($lagByShard),
            'lag_by_shard' => $lagByShard,
        ];
    }
}
