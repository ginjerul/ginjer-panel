<?php

namespace Ginjer\Network\Services\Perf;

/**
 * Turns how a server has been doing (a few minutes of TPS and tick times, entities, distances)
 * into suggestions. Each one points at a tool the panel already has; nothing here changes
 * anything. Pure functions on plain arrays, so the thresholds can be tested.
 *
 * One reading never decides anything: it needs a few minutes of data, because a single slow
 * tick (an autosave, a chunk burst) says nothing about the server.
 */
final class Diagnosis
{
    /** Below this TPS over the window, the server is running behind. */
    public const LAG_TPS = 18.0;

    /** A tick takes 50 ms at 20 TPS; over this on average there's no room left. */
    public const LAG_MSPT = 50.0;

    /** Under the limit, but a busy moment will push it over. */
    public const TIGHT_MSPT = 35.0;

    /** One tick this slow is a stutter players see. */
    public const SPIKE_MSPT = 100.0;

    public const MIN_SAMPLES = 5;

    public const ENTITIES_PER_PLAYER = 150;

    public const ENTITIES_TOTAL = 8000;

    public const TILE_ENTITIES = 4000;

    public const HEAP_FULL = 0.95;

    public const HIGH_VIEW = 8;

    public const HIGH_SIMULATION = 6;

    /**
     * A window from per-minute rows (the panel records them for shards) and the server's own
     * reef-metrics.json (any Reef server); either can be missing.
     *
     * @param  list<array{tps: ?float, mspt: ?float, players: ?int}>  $minutes  oldest first
     * @param  array<string, mixed>|null  $reef
     * @return array<string, mixed>
     */
    public static function window(array $minutes, ?array $reef): array
    {
        $tps = array_values(array_filter(array_column($minutes, 'tps'), fn ($v) => $v !== null));
        $mspt = array_values(array_filter(array_column($minutes, 'mspt'), fn ($v) => $v !== null));
        $window = [
            'samples' => count($tps),
            'tps_avg' => $tps === [] ? null : array_sum($tps) / count($tps),
            'tps_min' => $tps === [] ? null : min($tps),
            'mspt_avg' => $mspt === [] ? null : array_sum($mspt) / count($mspt),
            'mspt_max' => $mspt === [] ? null : max($mspt),
            'players' => null, 'entities' => null, 'tile_entities' => null, 'chunks' => null,
            'heap_used_mb' => null, 'heap_max_mb' => null, 'view' => null, 'simulation' => null,
        ];
        if ($reef !== null) {
            // the file has its own minutes: use them when the panel has no rows (a server that isn't a shard)
            if ($window['samples'] === 0 && isset($reef['tps']['5m'])) {
                $window['samples'] = self::MIN_SAMPLES; // 5 minute averages: enough to judge
                $window['tps_avg'] = (float) $reef['tps']['5m'];
                $window['tps_min'] = (float) min($reef['tps']['1m'] ?? 20, $reef['tps']['5m']);
                $window['mspt_avg'] = isset($reef['mspt_1m_avg']) ? (float) $reef['mspt_1m_avg'] : ($reef['mspt'] ?? null);
                $window['mspt_max'] = isset($reef['mspt_1m_max']) ? (float) $reef['mspt_1m_max'] : null;
            }
            foreach (['players' => 'players', 'entities' => 'entities', 'tile_entities' => 'tile_entities', 'chunks' => 'loaded_chunks',
                'heap_used_mb' => 'memory_used_mb', 'heap_max_mb' => 'memory_max_mb', 'view' => 'view_distance', 'simulation' => 'simulation_distance'] as $to => $from) {
                $window[$to] = isset($reef[$from]) ? (int) $reef[$from] : null;
            }
        }
        if ($window['players'] === null && $minutes !== []) {
            $last = end($minutes)['players'] ?? null;
            $window['players'] = $last === null ? null : (int) $last;
        }

        return $window;
    }

    /**
     * @param  array<string, mixed>  $w  from window()
     * @return list<array{id: string, level: string, title: string, detail: string, action: ?string}>
     *         action: optimizer, profile, advisor, hotspots, rebalance, memory, or null
     */
    public static function suggest(array $w): array
    {
        if (($w['samples'] ?? 0) < self::MIN_SAMPLES || $w['tps_avg'] === null) {
            return [['id' => 'collecting', 'level' => 'info', 'title' => 'Not enough data yet',
                'detail' => 'The panel needs a few minutes of TPS and tick times (from Nodes or Reef) before it suggests anything. A single slow tick says nothing.', 'action' => null]];
        }

        $out = [];
        $lagging = $w['tps_avg'] < self::LAG_TPS || ($w['mspt_avg'] ?? 0) > self::LAG_MSPT;
        $tight = !$lagging && ($w['mspt_avg'] ?? 0) > self::TIGHT_MSPT;
        $fmt = fn (?float $v) => $v === null ? '?' : number_format($v, 1);

        if ($lagging) {
            $out[] = ['id' => 'lagging', 'level' => 'danger', 'title' => 'Running behind',
                'detail' => "Over the last few minutes it averaged {$fmt($w['tps_avg'])} TPS and {$fmt($w['mspt_avg'])} ms per tick (a tick has 50 ms at 20 TPS). "
                    . 'Find out what takes the time with a profile, and apply the Performance profile if the view or simulation distance is high.',
                'action' => 'profile'];
        } elseif ($tight) {
            $out[] = ['id' => 'tight', 'level' => 'warning', 'title' => 'Little headroom',
                'detail' => "Ticks average {$fmt($w['mspt_avg'])} ms: still 20 TPS, but a busy moment (a fight, a farm, a chunk burst) will push it over 50 ms. Cheap settings now save a bad evening later.",
                'action' => 'optimizer'];
        } elseif (($w['mspt_max'] ?? 0) > self::SPIKE_MSPT && ($w['mspt_avg'] ?? 0) < self::TIGHT_MSPT) {
            $out[] = ['id' => 'spikes', 'level' => 'warning', 'title' => 'Occasional stutters',
                'detail' => "The average is fine ({$fmt($w['mspt_avg'])} ms) but the worst minute reached {$fmt($w['mspt_max'])} ms. That's usually a saving, garbage collection or one plugin's scheduled job. A profile recorded at the next stutter shows which.",
                'action' => 'profile'];
        }

        $players = max(1, (int) ($w['players'] ?? 0));
        $entities = $w['entities'] ?? null;
        if ($entities !== null && ($lagging || $tight) && ($entities > self::ENTITIES_TOTAL || ($w['players'] ?? 0) > 0 && $entities / $players > self::ENTITIES_PER_PLAYER)) {
            $out[] = ['id' => 'entities', 'level' => 'warning', 'title' => 'Many entities',
                'detail' => "$entities entities are loaded" . (($w['players'] ?? 0) > 0 ? ' for ' . (int) $w['players'] . ' player(s)' : '') . '. Mobs, items and armour stands are the usual cause: the lag hotspots page shows which chunks hold them, and clearing ground items is one click.',
                'action' => 'hotspots'];
        }
        if (($w['tile_entities'] ?? 0) > self::TILE_ENTITIES && ($lagging || $tight)) {
            $out[] = ['id' => 'tiles', 'level' => 'warning', 'title' => 'Many hoppers, furnaces and chests ticking',
                'detail' => "{$w['tile_entities']} block entities are loaded. Hopper chains and big furnace arrays are expensive; the lag hotspots page lists the worst chunks.",
                'action' => 'hotspots'];
        }
        if (($lagging || $tight) && (($w['view'] ?? 0) > self::HIGH_VIEW || ($w['simulation'] ?? 0) > self::HIGH_SIMULATION)) {
            $out[] = ['id' => 'distances', 'level' => 'info', 'title' => 'High view or simulation distance',
                'detail' => "View distance {$w['view']}, simulation distance {$w['simulation']}. Simulation distance is the biggest single saving (mobs, crops and redstone beyond it pause); 6 and 8 are barely noticeable.",
                'action' => 'optimizer'];
        }
        if ($lagging && ($w['heap_max_mb'] ?? 0) > 0 && ($w['heap_used_mb'] ?? 0) / $w['heap_max_mb'] > self::HEAP_FULL) {
            $out[] = ['id' => 'heap', 'level' => 'warning', 'title' => 'Memory may be the problem',
                'detail' => 'Java is using ' . round(100 * $w['heap_used_mb'] / $w['heap_max_mb']) . '% of its heap while the server lags. Garbage collection then eats tick time. The History page can suggest more RAM when this lasts.',
                'action' => 'memory'];
        }

        return $out;
    }

    /**
     * Across the shards of a network: one far busier or slower than the rest.
     *
     * @param  array<string, array<string, mixed>>  $windows  shard => window()
     * @return list<array{id: string, level: string, title: string, detail: string, action: ?string}>
     */
    public static function imbalance(array $windows): array
    {
        $ready = array_filter($windows, fn ($w) => ($w['samples'] ?? 0) >= self::MIN_SAMPLES && $w['mspt_avg'] !== null);
        if (count($ready) < 2) {
            return [];
        }
        $mspt = array_map(fn ($w) => $w['mspt_avg'], $ready);
        arsort($mspt);
        $busiest = array_key_first($mspt);
        $others = array_values(array_diff_key($mspt, [$busiest => 1]));
        $rest = array_sum($others) / count($others);
        if ($mspt[$busiest] > self::TIGHT_MSPT && $mspt[$busiest] > 2 * max(1.0, $rest)) {
            return [['id' => 'imbalance', 'level' => 'warning', 'title' => "$busiest carries far more than the others",
                'detail' => sprintf('%s averages %.1f ms per tick, the other shards %.1f ms. Moving the borders so players are spread evenly is exactly what Rebalance shards does; it shows the new borders on a map first.', $busiest, $mspt[$busiest], $rest),
                'action' => 'rebalance']];
        }

        return [];
    }
}
