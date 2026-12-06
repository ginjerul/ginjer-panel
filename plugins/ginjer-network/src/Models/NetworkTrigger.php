<?php

namespace Ginjer\Network\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "When this happens, do that": run console commands or post to Discord.
 *
 * @property int $id
 * @property int $network_id
 * @property string $name
 * @property string $event
 * @property string $action command or discord
 * @property ?string $payload
 * @property string $targets shard (the one it's about), shards, proxy, all
 * @property int $cooldown_minutes
 * @property bool $enabled
 * @property ?\Illuminate\Support\Carbon $last_fired_at
 * @property int $fired_in_hour
 * @property ?\Illuminate\Support\Carbon $hour_started_at
 */
class NetworkTrigger extends Model
{
    protected $table = 'ginjer_network_triggers';

    protected $fillable = ['network_id', 'name', 'event', 'action', 'payload', 'targets', 'cooldown_minutes', 'enabled', 'last_fired_at', 'fired_in_hour', 'hour_started_at'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'last_fired_at' => 'datetime', 'hour_started_at' => 'datetime', 'cooldown_minutes' => 'integer', 'fired_in_hour' => 'integer'];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }
}
