<?php

namespace Ginjer\Network\Services\War;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\NodesStatusService;
use Ginjer\Network\Services\Ops\Console;
use Ginjer\Network\Services\Ops\NetworkBackups;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Ginjer\Network\Services\Perf\Diagnosis;
use Ginjer\Network\Services\Perf\NetworkSummary;
use Ginjer\Network\Services\Perf\ServerMetrics;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Throwable;

/**
 * War mode: the settings that keep a server smooth while a lot of players fight, switched on for
 * every shard together and put back afterwards.
 *
 *  - Reef: lower the view and simulation distance sooner and not as far up again, clear dropped
 *    items, arrows and xp orbs every few minutes and keep fewer of them per chunk
 *  - Nodes (only what you choose): fewer attacks at once, chests that don't burst into items
 *  - one clear of ground items before the war starts
 *
 * The values before are saved on the network and written back when war mode ends, so nothing is
 * left changed. A shard that is offline gets its files changed anyway and uses them when it starts.
 */
class WarMode
{
    public const REEF = 'reef.yml';

    public const NODES = 'plugins/nodes/config.yml';

    public function __construct(
        private DaemonFileRepository $files,
        private NodesStatusService $nodes,
        private NetworkBackups $backups,
    ) {}

    /** @return array<string, mixed> */
    public static function settings(Network $network): array
    {
        return WarSettings::normalize($network->war_settings);
    }

    /**
     * Turns war mode on. Throws if the safety backup fails, before anything is changed.
     *
     * @return list<string> what happened, server by server
     */
    public function enable(Network $network, ?int $userId = null): array
    {
        $network->loadMissing('members.server');
        if ($network->war_mode) {
            return ['War mode is already on.'];
        }
        $settings = self::settings($network);
        $this->backups->safetyBackup($network, 'war mode');

        $report = [];
        $saved = [];
        $reached = [];
        foreach ($network->membersWithRole(MemberRole::Shard) as $member) {
            $server = $member->server;
            $name = $member->shard_name ?: $server->name;
            $mine = [];
            foreach ([self::REEF => WarSettings::reefChanges($settings), self::NODES => WarSettings::nodesChanges($settings)] as $path => $changes) {
                if ($changes === []) {
                    continue;
                }
                try {
                    $result = WarSettings::apply((string) $this->files->setServer($server)->getContent($path), $changes);
                    if ($result['saved'] !== []) {
                        $mine[$path] = $result['saved'];
                    }
                    $this->files->setServer($server)->putContent($path, $result['content']);
                    if ($result['missing'] !== []) {
                        $report[] = "$name: $path has no " . implode(', ', $result['missing']) . ' (left alone)';
                    }
                } catch (FileNotFoundException) {
                    $report[] = "$name: no $path, so its war settings weren't changed";
                } catch (Throwable $exception) {
                    $report[] = "$name: $path not changed ({$exception->getMessage()})";
                }
            }
            if ($mine !== []) {
                $saved[(string) $server->id] = $mine;
            }
            $reached[$name] = $server;
        }
        // saved first: if anything after this fails, ending war mode still knows what to put back
        $network->update(['war_mode' => true, 'war_started_at' => now(), 'war_saved' => $saved, 'war_start_at' => null]);
        rescue(fn () => WarHistory::begin($network, $settings), report: false);

        foreach ($reached as $name => $server) {
            $report[] = $this->reload($server, $name, $settings, true);
        }
        NetworkLog::record($network, 'war', 'War mode on', implode("\n", $report) ?: null, 'warning', $userId);

        return $report;
    }

    /** @return list<string> */
    public function disable(Network $network, ?int $userId = null): array
    {
        $network->loadMissing('members.server');
        if (!$network->war_mode) {
            return ['War mode is already off.'];
        }
        $saved = $network->war_saved ?? [];
        $report = [];
        foreach ($network->membersWithRole(MemberRole::Shard) as $member) {
            $server = $member->server;
            $name = $member->shard_name ?: $server->name;
            foreach ($saved[(string) $server->id] ?? [] as $path => $values) {
                try {
                    $result = WarSettings::restore((string) $this->files->setServer($server)->getContent($path), $values);
                    $this->files->setServer($server)->putContent($path, $result['content']);
                } catch (Throwable $exception) {
                    $report[] = "$name: $path not put back ({$exception->getMessage()})";
                }
            }
            $report[] = $this->reload($server, $name, [], false);
        }
        $network->update(['war_mode' => false, 'war_started_at' => null, 'war_saved' => null, 'war_end_at' => null]);
        $war = rescue(fn () => WarHistory::finish($network), null, false);
        if ($war?->stats !== null && $war->stats['minutes'] >= WarHistory::MIN_MINUTES) {
            $st = $war->stats;
            $report[] = sprintf('The war: %d minutes, up to %d players, worst TPS %s, %d minute(s) with a lagging shard. See "Next war" on the war page.', $st['minutes'], $st['peak_players'], $st['min_tps'] ?? '–', $st['lag_minutes']);
        }
        NetworkLog::record($network, 'war', 'War mode off', implode("\n", $report) ?: null, 'success', $userId);

        return $report;
    }

    /** Tells a running shard to read its files again, and (on start) clears what's lying around. */
    private function reload(Server $server, string $name, array $settings, bool $starting): string
    {
        $commands = ['reef reload', 'nodesadmin reload config'];
        if ($starting && ($settings['clear_on_start'] ?? false)) {
            $commands[] = 'reef clear all ' . (int) ($settings['clear_warn_seconds'] ?? 0);
        }
        try {
            Console::run($server, $commands);

            return "$name: " . ($starting ? 'war settings on' : 'settings back');
        } catch (Throwable) {
            return "$name: offline; " . ($starting ? 'it uses the war settings when it starts' : 'it uses the normal settings when it starts');
        }
    }

    /**
     * The things to look at before a war.
     *
     * @return list<array{level: string, title: string, detail: string}>
     */
    public function checklist(Network $network): array
    {
        $network->loadMissing('members.server');
        $lifecycle = app(ServerLifecycle::class);
        $metrics = app(ServerMetrics::class);
        $shards = $network->membersWithRole(MemberRole::Shard);
        $running = 0;
        $reefMissing = [];
        $entities = null;
        $liveLagging = [];
        foreach ($shards as $member) {
            $name = $member->shard_name ?: $member->server->name;
            if ($lifecycle->state($member->server) === 'running') {
                $running++;
            }
            if (!$this->exists($member->server, self::REEF)) {
                $reefMissing[] = $name;
            }
            $live = $metrics->reef($member->server);
            if ($live !== null && isset($live['entities'])) {
                $entities = ($entities ?? 0) + (int) $live['entities'];
            }
            // what the shard says about itself this minute, for a panel that hasn't recorded minutes yet
            if ($live !== null && (($live['tps']['1m'] ?? 20) < Diagnosis::LAG_TPS || ($live['mspt_1m_avg'] ?? 0) > Diagnosis::LAG_MSPT)) {
                $liveLagging[] = $name;
            }
        }
        $status = $this->nodes->status($network);
        $windows = NetworkSummary::windows($network);
        $lagging = array_values(array_unique([...array_keys(array_filter($windows, fn ($w) => ($w['samples'] ?? 0) >= Diagnosis::MIN_SAMPLES && (($w['tps_avg'] ?? 20) < Diagnosis::LAG_TPS || (($w['mspt_avg'] ?? 0) > Diagnosis::LAG_MSPT)))), ...$liveLagging]));

        return WarChecklist::evaluate([
            'now' => now(),
            'shards' => $shards->count(),
            'running' => $running,
            'reef_missing' => $reefMissing,
            'redis_ok' => $status['reachable'],
            'leader' => $status['leader'],
            'lagging' => $lagging,
            'unbalanced' => Diagnosis::imbalance($windows) !== [],
            'last_backup_at' => $network->last_backup_at,
            'backups_on' => (bool) $network->backup_before_risky,
            'maintenance' => (bool) $network->maintenance,
            'world_refreshed_at' => $network->world_refreshed_at,
            'entities' => $entities,
            'war_mode' => (bool) $network->war_mode,
        ]);
    }

    /**
     * Every shard's numbers right now, for watching a war: from Reef's own file (entities, chunks,
     * the distances in force) and Nodes' heartbeat.
     *
     * @return list<array<string, mixed>>
     */
    public function live(Network $network): array
    {
        $network->loadMissing('members.server');
        $metrics = app(ServerMetrics::class);
        $status = $this->nodes->status($network);
        $rows = [];
        foreach ($network->membersWithRole(MemberRole::Shard)->sortBy('shard_name') as $member) {
            $name = (string) ($member->shard_name ?: $member->server->name);
            $beat = $status['shards'][$name] ?? null;
            $reef = $metrics->reef($member->server);
            $rows[] = [
                'shard' => $name,
                'role' => $beat['role'] ?? null,
                'players' => $reef['players'] ?? ($beat['players'] ?? null),
                'tps' => $reef['tps']['1m'] ?? ($beat['tps'] ?? null),
                'mspt' => $reef['mspt_1m_avg'] ?? ($beat['mspt'] ?? null),
                'mspt_max' => $reef['mspt_1m_max'] ?? null,
                'entities' => $reef['entities'] ?? null,
                'chunks' => $reef['loaded_chunks'] ?? null,
                'view' => $reef['view_distance'] ?? null,
                'simulation' => $reef['simulation_distance'] ?? null,
            ];
        }

        return $rows;
    }

    private function exists(Server $server, string $path): bool
    {
        try {
            $this->files->setServer($server)->getContent($path, 1024);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
