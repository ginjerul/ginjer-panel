<?php

namespace Ginjer\Network\Jobs;

use App\Models\Server;
use App\Models\User;
use Filament\Notifications\Notification;
use Ginjer\Network\Services\Plugins\ServerAdvisor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Reads a server's plugins (and records a spark profile when asked), then keeps the result for the advisor page. */
class RunPluginAdvisor implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public int $serverId, public ?int $userId, public ?int $profileSeconds = null) {}

    public static function runningKey(int $serverId): string
    {
        return "ginjer-network:advisor-running:$serverId";
    }

    public function handle(ServerAdvisor $advisor): void
    {
        $server = Server::find($this->serverId);
        if ($server === null) {
            return;
        }
        $user = $this->userId ? User::find($this->userId) : null;
        Cache::put(self::runningKey($server->id), true, now()->addMinutes(20));
        try {
            $profile = $this->profileSeconds ? $advisor->profile($server, $this->profileSeconds) : null;
            $result = $advisor->analyze($server, $profile);
            $danger = collect($result['findings'])->where('level', 'danger')->count();
            $user && Notification::make()
                ->title("{$server->name}: " . count($result['findings']) . ' plugin finding(s)')
                ->body(($danger > 0 ? "$danger of them need attention. " : '') . (count($result['hints']) > 0 ? count($result['hints']) . ' setting(s) your plugins flag as performance-related.' : ''))
                ->color($danger > 0 ? 'warning' : 'success')
                ->sendToDatabase($user);
        } catch (Throwable $exception) {
            report($exception);
            $user && Notification::make()->title("{$server->name}: the plugin check failed")->body($exception->getMessage())->danger()->sendToDatabase($user);
        } finally {
            Cache::forget(self::runningKey($server->id));
        }
    }
}
