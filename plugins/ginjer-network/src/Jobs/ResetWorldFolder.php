<?php

namespace Ginjer\Network\Jobs;

use App\Models\Server;
use App\Models\User;
use Filament\Notifications\Notification;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Ops\Busy;
use Ginjer\Network\Services\Ops\NetworkBackups;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Ginjer\Network\Services\Ops\WorldTools;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Resets a world folder (the Nether, the End, any extra world) on the servers that have it: backup
 * first, stop those servers, rename the folder to "<name>.old-<time>", start them again. The server
 * generates a fresh one at its next start. The old folder stays until someone deletes it.
 */
class ResetWorldFolder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    /** @param  list<string>  $shards  shard names that have the folder */
    public function __construct(public int $networkId, public string $folder, public array $shards, public int $userId) {}

    public static function runningKey(int $networkId): string
    {
        return "ginjer-network:world-op:$networkId";
    }

    public function handle(WorldTools $tools, ServerLifecycle $lifecycle, NetworkBackups $backups): void
    {
        $network = Network::with('members.server')->findOrFail($this->networkId);
        $user = User::findOrFail($this->userId);
        $stamp = now()->format('Ymd-His');
        $touched = [];
        $running = [];
        Cache::put(self::runningKey($network->id), "Resetting {$this->folder}", now()->addHour());
        Busy::start($network->id, 60);

        try {
            if (($problems = WorldTools::resetProblems($network, $this->folder)) !== []) {
                throw new \RuntimeException($problems[0]);
            }
            $servers = [];
            foreach ($this->shards as $label) {
                $server = WorldTools::shard($network, $label) ?? throw new \RuntimeException("No shard called $label.");
                if (!$tools->exists($server, $this->folder)) {
                    continue; // not there (any more): nothing to reset
                }
                $servers[$label] = $server;
            }
            if ($servers === []) {
                throw new \RuntimeException("No shard has a folder called {$this->folder}.");
            }

            $backups->safetyBackup($network, "resetting {$this->folder}");

            $running = array_values(array_filter($servers, fn (Server $s) => $lifecycle->state($s) === 'running'));
            foreach ($running as $server) {
                rescue(fn () => $server->send("say Resetting {$this->folder}: this server restarts in a moment."), report: false);
            }
            if ($running !== []) {
                ServerLifecycle::sleep(10);
            }
            $stuck = $lifecycle->stopAll(array_values($servers), max(60, (int) $network->rolling_stop_timeout));
            if ($stuck !== []) {
                throw new \RuntimeException(implode(', ', array_map(fn ($s) => $s->name, $stuck)) . ' didn\'t stop, so nothing was changed.');
            }

            foreach ($servers as $label => $server) {
                $tools->rename($server, $this->folder, "{$this->folder}" . WorldTools::OLD . $stamp);
                $touched[] = $label;
            }
            $summary = "{$this->folder} was set aside as {$this->folder}" . WorldTools::OLD . "$stamp on " . implode(', ', $touched) . '; a fresh one is generated at the next start. Players who were inside it are put back at their coordinates in the new one.';
            NetworkLog::record($network, 'world', "Reset {$this->folder}", $summary, 'warning', $user->id);
            Notification::make()->title("{$this->folder} reset on " . count($touched) . ' shard(s)')->body($summary)->warning()->sendToDatabase($user);
        } catch (Throwable $exception) {
            report($exception);
            NetworkLog::record($network, 'world', "Resetting {$this->folder} failed", $exception->getMessage(), 'danger', $user->id);
            Notification::make()->title("Resetting {$this->folder} failed")->body($exception->getMessage() . ($touched === [] ? ' Nothing was changed.' : ' Already done: ' . implode(', ', $touched) . '.'))->danger()->sendToDatabase($user);
        } finally {
            foreach ($running as $server) {
                rescue(fn () => $lifecycle->start($server, max(60, (int) $network->rolling_start_timeout)), report: false);
            }
            Busy::stop($network->id);
            Cache::forget(self::runningKey($network->id));
        }
    }
}
