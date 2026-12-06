<?php

namespace Ginjer\Network\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One time war mode was on.
 *
 * @property int $id
 * @property int $network_id
 * @property \Illuminate\Support\Carbon $started_at
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?array $settings
 * @property ?array $stats
 */
class NetworkWar extends Model
{
    protected $table = 'ginjer_network_wars';

    protected $fillable = ['network_id', 'started_at', 'ended_at', 'settings', 'stats'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'settings' => 'array', 'stats' => 'array'];
    }
}
