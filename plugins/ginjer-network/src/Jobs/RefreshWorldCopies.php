<?php

namespace Ginjer\Network\Jobs;

use App\Models\Server;
use App\Models\User;
use Filament\Notifications\Notification;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkMember;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Ops\Busy;
use Ginjer\Network\Services\Ops\NetworkBackups;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Ginjer\Network\Services\Rebalance\ChunkMover;
use Ginjer\Network\Services\Rebalance\ShardMap;
use Ginjer\Network\Services\RegionList;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Every shard keeps its own copy of the world and only its own area is up to date there, so across
 * a border a player sees terrain as it was when the copy was made (SHARDING.md). This brings every
 * shard's copy of the other shards' land up to date: each chunk is copied from the shard that owns
 * it into the shards that don't. A shard never receives a chunk it owns, so nothing it saved is
 * overwritten, and the replaced files are kept as .ginjer-old.
 *
 * All shards are stopped meanwhile (a region file read while its server writes it can be torn).
 * Only region files changed since the last refresh are read, unless everything is asked for.
 */
class RefreshWorldCopies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 7200;

    public int $tries = 1;

    public function __construct(public int $networkId, public int $userId, public bool $everything = false) {}

    public function handle(ServerLifecycle $lifecycle, ChunkMover $mover, NetworkBackups $backups): void
    {
        $network = Network::with('members.server')->findOrFail($this->networkId);
        $user = User::findOrFail($this->userId);
        $shards = $network->membersWithRole(MemberRole::Shard)->mapWithKeys(fn (NetworkMember $m) => [$m->shard_name => $m->server])->all();
        $proxy = $network->membersWithRole(MemberRole::Proxy)->first()?->server;
        $world = $network->world ?: 'world';
        $wasRunning = array_values(array_filter([$proxy, ...array_values($shards)], fn (?Server $s) => $s && $lifecycle->state($s) === 'running'));
        $startedAt = now();
        Cache::put(ResetWorldFolder::runningKey($network->id), 'Refreshing the shards\' copies of the world', now()->addHours(2));
        Busy::start($network->id, 180);

        try {
            if (count($shards) < 2) {
                throw new \RuntimeException('A network needs at least two shards for this.');
            }
            $map = new ShardMap(RegionList::parse((string) $network->regions));
            $backups->safetyBackup($network, 'refreshing the world copies');

            foreach (array_values($shards) as $server) {
                rescue(fn () => $server->send('say Restarting to refresh the world. Back in a few minutes!'), report: false);
            }
            ServerLifecycle::sleep(10);
            $stuck = $proxy ? $lifecycle->stopAll([$proxy]) : [];
            $stuck = [...$stuck, ...$lifecycle->stopAll(array_values($shards), max(60, (int) $network->rolling_stop_timeout))];
            if ($stuck !== []) {
                throw new \RuntimeException(implode(', ', array_map(fn ($s) => $s->name, $stuck)) . ' didn\'t stop, so no world files were touched.');
            }

            // a few minutes of slack: a file saved while the shards were stopping counts as changed
            $since = $this->everything || $network->world_refreshed_at === null ? null : $network->world_refreshed_at->copy()->subMinutes(10);
            $plan = $mover->planRefresh($shards, $world, $map, $since);
            $copied = $mover->apply($shards, $world, $plan['moves']);
            $network->update(['world_refreshed_at' => $startedAt]);

            $summary = "Looked at {$plan['looked']} region file(s)" . ($since ? ' changed since the last refresh' : '') . ", copied $copied chunk(s) into the shards that didn't have them up to date. The replaced files are kept as .ginjer-old.";
            NetworkLog::record($network, 'world', 'World copies refreshed', $summary, 'success', $user->id);
            Notification::make()->title("{$network->name}: world copies refreshed")->body($summary . ' The network is starting again.')->success()->sendToDatabase($user);
        } catch (Throwable $exception) {
            report($exception);
            NetworkLog::record($network, 'world', 'Refreshing the world copies failed', $exception->getMessage(), 'danger', $user->id);
            Notification::make()->title("Refreshing {$network->name} failed")->body($exception->getMessage() . ' The servers that were running are starting again.')->danger()->sendToDatabase($user);
        } finally {
            $order = collect($wasRunning)->sortBy(fn (Server $s) => $s->is($proxy) ? 2 : ($network->leader()?->server_id === $s->id ? 0 : 1))->values()->all();
            foreach ($order as $server) {
                rescue(fn () => $lifecycle->start($server, max(60, (int) $network->rolling_start_timeout)), report: false);
            }
            Busy::stop($network->id);
            Cache::forget(ResetWorldFolder::runningKey($network->id));
        }
    }
}
