<?php

namespace Ginjer\Network\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Ginjer\Network\Jobs\ChangeWarMode;
use Ginjer\Network\Models\Network;
use Illuminate\Console\Command;

/** Runs every minute: starts and ends war mode at the times planned on a network. */
class WarCommand extends Command
{
    protected $signature = 'p:ginjer:war';

    protected $description = 'Start and end Ginjer networks\' war mode at their planned times';

    public function handle(): int
    {
        $admin = null;
        foreach (Network::query()->where(fn ($q) => $q->whereNotNull('war_start_at')->orWhereNotNull('war_end_at'))->get() as $network) {
            $admin ??= User::query()->whereHas('roles', fn ($q) => $q->where('name', Role::ROOT_ADMIN))->value('id');
            // the planned time is cleared first: a failed start (no backup) must not be tried again every minute
            if ($network->war_start_at !== null && $network->war_start_at->lte(now())) {
                $network->update(['war_start_at' => null]);
                if (!$network->war_mode) {
                    ChangeWarMode::dispatch($network->id, true, $admin ? (int) $admin : null);
                    $this->line("{$network->name}: war mode starting");
                }
            }
            if ($network->war_end_at !== null && $network->war_end_at->lte(now())) {
                $network->update(['war_end_at' => null]);
                if ($network->war_mode) {
                    ChangeWarMode::dispatch($network->id, false, $admin ? (int) $admin : null);
                    $this->line("{$network->name}: war mode ending");
                }
            }
        }

        return self::SUCCESS;
    }
}
