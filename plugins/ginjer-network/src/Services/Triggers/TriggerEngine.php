<?php

namespace Ginjer\Network\Services\Triggers;

use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Jobs\PostToDiscord;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkTrigger;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Ops\Console;
use Ginjer\Network\Services\Players\PlayerAdmin;
use Throwable;

/**
 * Runs the network's triggers when something happens. It can't loop and can't be flooded:
 *  - a trigger waits its cooldown (at least a minute) between runs, and runs at most MAX_PER_HOUR
 *    times an hour, whatever happens
 *  - there is no "restart a shard" action (restart-on-lag exists, and a restart raises a "down"
 *    event of its own)
 *  - what gets put into a command or message are shard names and player names that pass
 *    PlayerAdmin::validName, never free text from a player
 * Planned work (updates, restarts, backups) raises no health events, so it triggers nothing.
 */
class TriggerEngine
{
    public const EVENTS = [
        'shard.down' => 'A shard goes down',
        'shard.back' => 'A shard is back',
        'shard.lag' => 'A shard starts lagging',
        'shard.lag_over' => 'A shard stops lagging',
        'shard.silent' => 'A shard stops reporting to Redis',
        'shard.syncing' => 'A shard reports to Redis again',
        'backup.done' => 'A network backup finishes',
        'backup.failed' => 'A network backup fails',
        'players.joined' => 'Players join the network',
        'players.left' => 'Players leave the network',
    ];

    public const MAX_PER_HOUR = 12;

    public const MAX_COMMANDS = 5;

    /** Which health alert kind raises which event. */
    public const ALERT_EVENTS = ['down' => 'shard.down', 'back' => 'shard.back', 'lag' => 'shard.lag', 'lag_restart' => 'shard.lag', 'lag_over' => 'shard.lag_over', 'silent' => 'shard.silent', 'syncing' => 'shard.syncing'];

    /** @param  list<array{kind?: string, shard?: string, body?: string}>  $alerts  from HealthRules */
    public static function onAlerts(Network $network, array $alerts): void
    {
        foreach ($alerts as $alert) {
            $event = self::ALERT_EVENTS[$alert['kind'] ?? ''] ?? null;
            if ($event !== null) {
                self::fire($network, $event, ['shard' => $alert['shard'] ?? null, 'detail' => $alert['body'] ?? '']);
            }
        }
    }

    /**
     * @param  array{shard?: ?string, detail?: string, players?: list<string>}  $context
     * @return int how many triggers ran
     */
    public static function fire(Network $network, string $event, array $context = []): int
    {
        $ran = 0;
        foreach (NetworkTrigger::where('network_id', $network->id)->where('event', $event)->where('enabled', true)->get() as $trigger) {
            if (!self::allowed($trigger)) {
                continue;
            }
            $trigger->forceFill([
                'last_fired_at' => now(),
                'fired_in_hour' => ($trigger->hour_started_at !== null && $trigger->hour_started_at->gt(now()->subHour())) ? $trigger->fired_in_hour + 1 : 1,
                'hour_started_at' => ($trigger->hour_started_at !== null && $trigger->hour_started_at->gt(now()->subHour())) ? $trigger->hour_started_at : now(),
            ])->save();
            try {
                self::run($network, $trigger, $event, $context);
                $ran++;
            } catch (Throwable $exception) {
                NetworkLog::record($network, 'trigger', "Trigger \"{$trigger->name}\" failed", $exception->getMessage(), 'warning', null);
            }
        }

        return $ran;
    }

    /** Cooldown and the hourly cap. */
    public static function allowed(NetworkTrigger $trigger): bool
    {
        if ($trigger->last_fired_at !== null && $trigger->last_fired_at->gt(now()->subMinutes(max(1, $trigger->cooldown_minutes)))) {
            return false;
        }
        $thisHour = $trigger->hour_started_at !== null && $trigger->hour_started_at->gt(now()->subHour());

        return !($thisHour && $trigger->fired_in_hour >= self::MAX_PER_HOUR);
    }

    /**
     * The text of a command or message with its placeholders filled in: {network}, {shard}, {players}
     * (the names, comma separated) and {detail}. Only validated names go in; anything else becomes empty.
     *
     * @param  array{shard?: ?string, detail?: string, players?: list<string>}  $context
     */
    public static function fill(string $template, Network $network, array $context): string
    {
        $shard = isset($context['shard']) && preg_match('/^[A-Za-z0-9_.-]{1,32}$/', (string) $context['shard']) ? $context['shard'] : '';
        $players = implode(', ', array_slice(array_filter($context['players'] ?? [], fn ($n) => PlayerAdmin::validName((string) $n)), 0, 15));

        return strtr($template, ['{network}' => $network->name, '{shard}' => $shard, '{players}' => $players, '{detail}' => (string) ($context['detail'] ?? '')]);
    }

    /** @param  array{shard?: ?string, detail?: string, players?: list<string>}  $context */
    private static function run(Network $network, NetworkTrigger $trigger, string $event, array $context): void
    {
        if ($trigger->action === 'discord') {
            if (blank($network->discord_webhook)) {
                throw new \RuntimeException('The network has no Discord webhook (set it under Discord on the network).');
            }
            PostToDiscord::dispatch($network->id, self::EVENTS[$event] ?? $event, self::fill((string) $trigger->payload, $network, $context), in_array($event, ['shard.down', 'backup.failed', 'shard.lag'], true) ? 'danger' : 'info', null);

            return;
        }

        $lines = array_slice(array_values(array_filter(array_map(fn ($l) => mb_substr(ltrim(trim(self::fill($l, $network, $context)), '/'), 0, 200), preg_split('/\R/', (string) $trigger->payload) ?: []))), 0, self::MAX_COMMANDS);
        $roles = match ($trigger->targets) {
            'proxy' => [MemberRole::Proxy],
            'all' => [MemberRole::Shard, MemberRole::Proxy],
            default => [MemberRole::Shard],
        };
        $only = $trigger->targets === 'shard' ? ($context['shard'] ?? null) : null;
        if ($trigger->targets === 'shard' && $only === null) {
            throw new \RuntimeException('This event isn\'t about one shard, so "the shard it\'s about" has nowhere to send the command.');
        }
        $sent = 0;
        foreach ($network->loadMissing('members.server')->members->filter(fn ($m) => in_array($m->role, $roles, true) && ($only === null || $m->shard_name === $only)) as $member) {
            try {
                Console::run($member->server, $lines);
                $sent++;
            } catch (Throwable) {
                // not running: it can't run a command
            }
        }
        NetworkLog::record($network, 'trigger', "Trigger \"{$trigger->name}\" ran on $sent server(s)", implode("\n", $lines), 'info', null);
    }
}
