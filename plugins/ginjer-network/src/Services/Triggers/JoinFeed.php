<?php

namespace Ginjer\Network\Services\Triggers;

use Ginjer\Network\Jobs\PostToDiscord;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\NodesStatusService;
use Illuminate\Support\Facades\Cache;

/**
 * Who joined and who left the network since the last minute, from Nodes' presence in Redis (one
 * entry per player UUID, so moving between shards is neither). Feeds the join/leave triggers and,
 * when switched on, a Discord message with one line per minute.
 *
 * Safe against its own noise:
 *  - the first look after the panel (or the cache) starts only remembers who is online
 *  - a minute where Redis can't be read changes nothing
 *  - a sudden loss of nearly everybody at once is an outage, not a crowd leaving: it isn't announced
 */
final class JoinFeed
{
    public const MAX_NAMES = 15;

    /**
     * @param  array<string, string>  $previous  uuid => name
     * @param  array<string, string>  $now  uuid => name
     * @return array{joined: list<string>, left: list<string>}
     */
    public static function diff(array $previous, array $now): array
    {
        $joined = array_values(array_diff_key($now, $previous));
        $left = array_values(array_diff_key($previous, $now));
        // most of the network gone in one minute: a shard or Redis went away
        if (count($previous) >= 10 && count($left) >= 0.8 * count($previous)) {
            $left = [];
        }
        sort($joined, SORT_NATURAL | SORT_FLAG_CASE);
        sort($left, SORT_NATURAL | SORT_FLAG_CASE);

        return ['joined' => $joined, 'left' => $left];
    }

    /** One Discord line: "➕ A, B and 3 more joined · ➖ C left". */
    public static function message(array $joined, array $left): string
    {
        $part = function (array $names, string $verb, string $icon): ?string {
            if ($names === []) {
                return null;
            }
            $shown = array_map(fn ($n) => preg_replace('/([\\\\*_`~|>])/', '\\\\$1', (string) $n), array_slice($names, 0, self::MAX_NAMES)); // no markdown from a name
            $more = count($names) - count($shown);

            return "$icon " . implode(', ', $shown) . ($more > 0 ? " and $more more" : '') . " $verb";
        };

        return implode(' · ', array_filter([$part($joined, 'joined', '➕'), $part($left, 'left', '➖')]));
    }

    public static function tick(Network $network, NodesStatusService $nodes): void
    {
        $presence = $nodes->presence($network);
        if (!$presence['reachable']) {
            return;
        }
        $now = [];
        foreach ($presence['players'] as $p) {
            $now[$p['uuid']] = $p['name'];
        }
        $key = "ginjer-network:feed:{$network->id}";
        $previous = Cache::get($key);
        Cache::forever($key, $now);
        if ($previous === null) {
            return; // the first look: nobody is "new"
        }

        ['joined' => $joined, 'left' => $left] = self::diff($previous, $now);
        if ($joined === [] && $left === []) {
            return;
        }
        if ($network->join_feed && filled($network->discord_webhook)) {
            PostToDiscord::dispatch($network->id, 'Players', self::message($joined, $left), 'info', null);
        }
        if ($joined !== []) {
            TriggerEngine::fire($network, 'players.joined', ['players' => $joined, 'detail' => self::message($joined, [])]);
        }
        if ($left !== []) {
            TriggerEngine::fire($network, 'players.left', ['players' => $left, 'detail' => self::message([], $left)]);
        }
    }
}
