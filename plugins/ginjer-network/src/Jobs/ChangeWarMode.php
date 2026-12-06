<?php

namespace Ginjer\Network\Jobs;

use App\Models\User;
use Filament\Notifications\Notification;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\War\WarMode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Turns war mode on or off (a safety backup comes first, which can take a while). */
class ChangeWarMode implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 4000;

    public int $tries = 1;

    public function __construct(public int $networkId, public bool $on, public ?int $userId = null) {}

    public function handle(WarMode $war): void
    {
        $network = Network::with('members.server')->find($this->networkId);
        if ($network === null) {
            return;
        }
        $user = $this->userId ? User::find($this->userId) : null;
        try {
            $report = $this->on ? $war->enable($network, $this->userId) : $war->disable($network, $this->userId);
            if ($user) {
                Notification::make()->title($network->name . ($this->on ? ': war mode is on' : ': war mode is off'))->body(implode("\n", $report))->success()->sendToDatabase($user);
            }
        } catch (Throwable $exception) {
            report($exception);
            NetworkLog::record($network, 'war', ($this->on ? 'War mode didn\'t start' : 'War mode didn\'t end'), $exception->getMessage(), 'danger', $this->userId);
            if ($user) {
                Notification::make()->title($network->name . ': war mode ' . ($this->on ? 'didn\'t start' : 'didn\'t end'))->body($exception->getMessage())->danger()->sendToDatabase($user);
            }
        }
    }
}
