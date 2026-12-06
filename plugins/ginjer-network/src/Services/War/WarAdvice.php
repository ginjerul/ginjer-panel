<?php

namespace Ginjer\Network\Services\War;

/**
 * Suggestions for the next war from how the last ones went. Only what the numbers show: no
 * suggestion appears without a war to point at, and each says which ones.
 */
final class WarAdvice
{
    /** The share of a war's minutes with a lagging shard that counts as "it lagged". */
    public const LAGGED = 0.10;

    /** Below this share, and with good TPS, a war went well. */
    public const SMOOTH = 0.02;

    public const SMOOTH_MIN_TPS = 19.0;

    /**
     * @param  array<string, mixed>  $settings  the current war settings (WarSettings::normalize)
     * @param  list<array{stats: array<string, mixed>, started_at: string}>  $wars  newest first; only ones with stats
     * @return list<array{id: string, level: string, title: string, detail: string, changes: array<string, mixed>, link: ?string}>
     */
    public static function suggest(array $settings, array $wars): array
    {
        $wars = array_values(array_filter($wars, fn ($w) => ($w['stats']['minutes'] ?? 0) >= WarHistory::MIN_MINUTES));
        if ($wars === []) {
            return [self::row('none', 'info', 'No war to learn from yet', 'Suggestions appear after a war that ran with war mode on for at least ' . WarHistory::MIN_MINUTES . ' minutes. Start war mode shortly before the next one and end it afterwards.')];
        }
        $out = [];
        $recent = array_slice($wars, 0, 3);
        $latest = $recent[0];
        $share = fn (array $w) => $w['stats']['minutes'] > 0 ? $w['stats']['lag_minutes'] / $w['stats']['minutes'] : 0.0;
        $when = fn (array $w) => \Illuminate\Support\Carbon::parse($w['started_at'])->format('M j');
        $lagged = $share($latest) >= self::LAGGED || ($latest['stats']['min_tps'] ?? 20) < 15;

        // the same shard took the lag again and again: the border is in the wrong place
        $worst = [];
        foreach ($recent as $w) {
            if (($w['stats']['lag_minutes'] ?? 0) >= 3 && ($w['stats']['worst_shard'] ?? null) !== null) {
                $worst[$w['stats']['worst_shard']][] = $when($w);
            }
        }
        foreach ($worst as $shard => $dates) {
            if (count($dates) >= 2) {
                $out[] = self::row('rebalance', 'warning', "$shard lagged in " . count($dates) . ' of the last ' . count($recent) . ' wars',
                    "The fighting keeps landing on $shard (" . implode(', ', $dates) . '). Settings only lighten the load; moving a border so that land is shared with another shard spreads it. Rebalance shards proposes new borders from where players actually are.', [], 'rebalance');
            }
        }

        if ($lagged) {
            $changes = [];
            $notes = [];
            if ($settings['min_view'] > 3) {
                $changes['min_view'] = $settings['min_view'] - 1;
                $notes[] = "lowest view distance {$settings['min_view']} → {$changes['min_view']}";
            }
            if ($settings['min_simulation'] > 2) {
                $changes['min_simulation'] = $settings['min_simulation'] - 1;
                $notes[] = "lowest simulation distance {$settings['min_simulation']} → {$changes['min_simulation']}";
            }
            if ($settings['lower_above_mspt'] > 35) {
                $changes['lower_above_mspt'] = 35.0;
                $notes[] = "lower the distances above 35 ms instead of {$settings['lower_above_mspt']}";
            }
            if ($settings['clear_every_minutes'] > 5) {
                $changes['clear_every_minutes'] = 5;
                $notes[] = "clear ground items every 5 minutes instead of {$settings['clear_every_minutes']}";
            }
            $facts = sprintf('%d of %d minutes had a lagging shard on %s, the worst tick %s ms and TPS down to %s.', $latest['stats']['lag_minutes'], $latest['stats']['minutes'], $when($latest),
                $latest['stats']['max_mspt'] ?? '–', $latest['stats']['min_tps'] ?? '–');
            $out[] = $changes === []
                ? self::row('lagged-at-limit', 'danger', 'The last war lagged even at the lowest settings', $facts . ' War mode is already as strict as the suggestions go, so the cost is elsewhere: profile a shard during the next fight (the Plugin advisor on its server page), or give the busiest area its own shard (Rebalance, or a new split).', [], 'advisor')
                : self::row('lagged', 'danger', 'The last war lagged: be stricter', $facts . ' Try: ' . implode('; ', $notes) . '.', $changes);
        } elseif (count($recent) >= 2 && collect($recent)->every(fn ($w) => $share($w) < self::SMOOTH && ($w['stats']['min_tps'] ?? 0) >= self::SMOOTH_MIN_TPS)
            && ($settings['min_view'] < 6 || $settings['min_simulation'] < 4)) {
            $changes = ['min_view' => min(6, $settings['min_view'] + 1), 'min_simulation' => min(4, $settings['min_simulation'] + 1)];
            $out[] = self::row('smooth', 'info', 'The last ' . count($recent) . ' wars ran smoothly', 'No lag worth mentioning (worst TPS ' . min(array_map(fn ($w) => $w['stats']['min_tps'] ?? 20, $recent)) . '). There\'s room to let players see further: lowest view distance '
                . "{$settings['min_view']} → {$changes['min_view']}, simulation {$settings['min_simulation']} → {$changes['min_simulation']}.", $changes);
        }

        // more players each war
        if (count($recent) >= 2) {
            $before = array_map(fn ($w) => $w['stats']['peak_players'] ?? 0, array_slice($recent, 1));
            $avg = array_sum($before) / count($before);
            $now = $latest['stats']['peak_players'] ?? 0;
            if ($avg > 0 && $now >= $avg * 1.3 && $now - $avg >= 5) {
                $out[] = self::row('growing', 'info', 'More players take part each war', "{$when($latest)} peaked at $now players against " . round($avg) . ' before. The settings that were enough may not be next time; start war mode early enough for the backup and the first clear.');
            }
        }
        if ($out === []) {
            $out[] = self::row('ok', 'info', 'Nothing to change', 'The last war lagged little or lagged too briefly to read anything into it, and the settings are where the history says they should be.');
        }

        return $out;
    }

    /** @return array{id: string, level: string, title: string, detail: string, changes: array<string, mixed>, link: ?string} */
    private static function row(string $id, string $level, string $title, string $detail, array $changes = [], ?string $link = null): array
    {
        return ['id' => $id, 'level' => $level, 'title' => $title, 'detail' => $detail, 'changes' => $changes, 'link' => $link];
    }
}
