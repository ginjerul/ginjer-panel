<?php

namespace Ginjer\Network\Services\Metrics;

use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\NodesStatusService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A network's numbers in Prometheus' text format (version 0.0.4), for Grafana. It reads only what
 * Nodes keeps in Redis, cached for 15 seconds, so a scrape every few seconds costs nothing.
 * Nothing per player: that would add a series for every name that ever joins.
 */
final class PrometheusText
{
    /** A heartbeat older than this means the shard isn't reporting. */
    public const FRESH_SECONDS = 120;

    public static function token(Network $network, bool $rotate = false): string
    {
        if ($rotate || blank($network->metrics_token)) {
            $network->forceFill(['metrics_token' => Str::random(40)])->saveQuietly();
        }

        return $network->metrics_token;
    }

    public static function url(Network $network): string
    {
        return url('/ginjer-metrics/' . self::token($network));
    }

    /** The value of a label: backslash, quote and newline are escaped, as the format requires. */
    public static function label(string $value): string
    {
        return str_replace(["\\", "\"", "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    public function render(Network $network): string
    {
        return Cache::remember("ginjer-network:prometheus:{$network->id}", 15, function () use ($network) {
            $status = app(NodesStatusService::class)->status($network);
            $shards = [];
            foreach ($network->loadMissing('members')->membersWithRole(MemberRole::Shard)->sortBy('shard_name') as $member) {
                $live = $status['shards'][$member->shard_name] ?? null;
                $fresh = $live !== null && $live['seen'] !== null && $live['seen']->gt(now()->subSeconds(self::FRESH_SECONDS));
                $shards[(string) $member->shard_name] = [
                    'up' => $fresh, 'leader' => $live !== null && $live['role'] === 'leader',
                    'players' => $fresh ? $live['players'] : null, 'tps' => $fresh ? $live['tps'] : null, 'mspt' => $fresh ? $live['mspt'] : null,
                    'age' => $live !== null && $live['seen'] !== null ? max(0, now()->getTimestamp() - $live['seen']->getTimestamp()) : null,
                ];
            }

            return self::format($network->name, $status['reachable'], (bool) $network->maintenance, $shards);
        });
    }

    /**
     * @param  array<string, array{up: bool, leader: bool, players: ?int, tps: ?float, mspt: ?float, age: ?int}>  $shards
     */
    public static function format(string $network, bool $redisUp, bool $maintenance, array $shards): string
    {
        $n = self::label($network);
        $out = [];
        $metric = function (string $name, string $help, string $type, array $samples) use (&$out) {
            if ($samples === []) {
                return;
            }
            $out[] = "# HELP $name $help";
            $out[] = "# TYPE $name $type";
            foreach ($samples as [$labels, $value]) {
                $out[] = $name . ($labels === '' ? '' : '{' . $labels . '}') . ' ' . self::number($value);
            }
        };
        $each = function (callable $pick) use ($shards, $n) {
            $samples = [];
            foreach ($shards as $name => $s) {
                $value = $pick($s);
                if ($value !== null) {
                    $samples[] = ["network=\"$n\",shard=\"" . self::label($name) . '"', $value];
                }
            }

            return $samples;
        };

        $metric('ginjer_redis_up', 'Whether the panel could read the network\'s Redis.', 'gauge', [["network=\"$n\"", $redisUp ? 1 : 0]]);
        $metric('ginjer_network_maintenance', 'Whether maintenance mode is on.', 'gauge', [["network=\"$n\"", $maintenance ? 1 : 0]]);
        $metric('ginjer_network_shards', 'Shards in the network.', 'gauge', [["network=\"$n\"", count($shards)]]);
        $metric('ginjer_network_players', 'Players online on all shards (as Nodes reports them).', 'gauge', [["network=\"$n\"", array_sum(array_map(fn ($s) => $s['players'] ?? 0, $shards))]]);
        $metric('ginjer_shard_up', '1 when the shard\'s Nodes reported in the last two minutes.', 'gauge', $each(fn ($s) => $s['up'] ? 1 : 0));
        $metric('ginjer_shard_leader', '1 for the shard holding the Nodes leader lock.', 'gauge', $each(fn ($s) => $s['leader'] ? 1 : 0));
        $metric('ginjer_shard_players', 'Players online on the shard.', 'gauge', $each(fn ($s) => $s['players']));
        $metric('ginjer_shard_tps', 'Ticks per second (1 minute average, at most 20).', 'gauge', $each(fn ($s) => $s['tps']));
        $metric('ginjer_shard_tick_duration_seconds', 'Average time of a server tick; 0.05 is the limit for 20 TPS.', 'gauge', $each(fn ($s) => $s['mspt'] === null ? null : $s['mspt'] / 1000));
        $metric('ginjer_shard_heartbeat_age_seconds', 'Seconds since the shard last reported to Redis.', 'gauge', $each(fn ($s) => $s['age']));

        return implode("\n", $out) . "\n";
    }

    private static function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $text === '' || $text === '-' ? '0' : $text;
    }
}
