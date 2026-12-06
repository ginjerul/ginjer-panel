<?php

namespace Ginjer\Network\Jobs;

use App\Models\User;
use Filament\Notifications\Notification;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Ops\Busy;
use Ginjer\Network\Services\Ops\NetworkBackups;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class TakeNetworkBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $networkId, public ?int $userId = null) {}

    public function handle(NetworkBackups $backups): void
    {
        $network = Network::findOrFail($this->networkId);
        $user = $this->userId ? User::find($this->userId) : null;
        Busy::start($network->id, 10);
        try {
            $result = $backups->take($network);
            \Ginjer\Network\Services\Activity\NetworkLog::record($network, 'backup', 'Network backup started (' . count($result['backup']->backups) . ' servers)', $result['problems'] === [] ? null : implode(' ', $result['problems']), $result['problems'] === [] ? 'info' : 'warning', $user?->id);
            $user && Notification::make()
                ->title("Backing up {$network->name}")
                ->body('Started a backup of ' . count($result['backup']->backups) . ' server(s).' . ($result['problems'] === [] ? '' : ' ' . implode(' ', $result['problems'])))
                ->color($result['problems'] === [] ? 'success' : 'warning')
                ->sendToDatabase($user);
        } catch (Throwable $exception) {
            report($exception);
            rescue(fn () => \Ginjer\Network\Services\Triggers\TriggerEngine::fire($network, 'backup.failed', ['detail' => $exception->getMessage()]), report: false);
            \Ginjer\Network\Services\Activity\NetworkLog::record($network, 'backup.failed', 'Network backup failed', $exception->getMessage(), 'danger', $user?->id);
            $user && Notification::make()->title("Backing up {$network->name} failed")->body($exception->getMessage())->danger()->sendToDatabase($user);
        } finally {
            Busy::stop($network->id);
        }
    }
}
