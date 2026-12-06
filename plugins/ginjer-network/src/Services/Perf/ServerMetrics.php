<?php

namespace Ginjer\Network\Services\Perf;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkMember;
use Ginjer\Network\Models\ShardMetric;
use Ginjer\Network\Services\NodesStatusService;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Where a server's TPS and tick times come from. */
class ServerMetrics
{
    /** Older than this, reef-metrics.json is from a server that isn't running any more. */
    public const STALE_SECONDS = 60;

    public const MINUTES = 15;

    public const FILE = 'reef-metrics.json';

    public function __construct(private DaemonFileRepository $files) {}

    /**
     * What the server's own Reef wrote in the last minute (reef-metrics.json), or null when
     * there's no such file (not Reef, never started) or it's stale.
     *
     * @return array<string, mixed>|null
     */
    public function reef(Server $server): ?array
    {
        try {
            $json = json_decode((string) $this->files->setServer($server)->getContent(self::FILE, 64 * 1024), true);
        } catch (FileNotFoundException) {
            return null;
        } catch (Throwable) {
            return null;
        }
        if (!is_array($json) || !isset($json['generated'])) {
            return null;
        }
        $age = (int) max(0, now()->getTimestamp() - intdiv((int) $json['generated'], 1000));

        return $age > self::STALE_SECONDS ? null : $json + ['age' => $age];
    }

    /**
     * The panel's own per-minute rows for a server that's a shard of a network, oldest first.
     *
     * @return list<array{tps: ?float, mspt: ?float, players: ?int}>
     */
    public function minutes(Server $server, int $minutes = self::MINUTES): array
    {
        $member = NetworkMember::where('server_id', $server->id)->where('role', MemberRole::Shard)->first();
        if ($member === null || blank($member->shard_name)) {
            return [];
        }

        return ShardMetric::where('network_id', $member->network_id)->where('shard', $member->shard_name)
            ->where('recorded_at', '>=', now()->subMinutes($minutes))->orderBy('recorded_at')->get()
            ->map(fn (ShardMetric $m) => ['tps' => $m->tps, 'mspt' => $m->mspt, 'players' => $m->players])->all();
    }

    /** @return array<string, mixed> Diagnosis::window() for this server */
    public function window(Server $server): array
    {
        return Diagnosis::window($this->minutes($server), $this->reef($server));
    }

    /**
     * For lists: how a whole network is doing from the Nodes heartbeats in Redis, with no Wings
     * calls. Cached for 15 seconds so a page of networks costs one Redis read each, once.
     *
     * @return array{reporting: int, shards: int, tps: ?float, mspt: ?float, players: int}
     */
    public static function live(Network $network): array
    {
        return Cache::remember("ginjer-network:live:{$network->id}", 15, function () use ($network) {
            $shards = $network->loadMissing('members')->membersWithRole(MemberRole::Shard)->count();
            $status = app(NodesStatusService::class)->status($network);
            $rows = array_filter($status['shards'], fn ($s) => $s['seen'] !== null && $s['seen']->gt(now()->subMinutes(2)));

            return [
                'shards' => $shards,
                'reporting' => count($rows),
                'tps' => $rows === [] ? null : min(array_filter(array_column($rows, 'tps'), fn ($v) => $v !== null) ?: [null]),
                'mspt' => $rows === [] ? null : max(array_filter(array_column($rows, 'mspt'), fn ($v) => $v !== null) ?: [null]),
                'players' => (int) array_sum(array_column($rows, 'players')),
            ];
        });
    }
}
