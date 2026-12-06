<?php

namespace Ginjer\Network\Services\Ops;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;

/**
 * World folders across a network. Only the main world is sharded (each shard keeps its own copy and
 * is up to date for its own area); the Nether, the End and any other world live on one server, the
 * leader. So:
 *  - resetting a dimension is an action on the servers that have its folder, and the old folder is
 *    renamed, never deleted
 *  - the main world is never reset or replaced from here: every shard holds the only current copy
 *    of its own area, so replacing it from one shard would destroy the others' land. Backups and
 *    Rebalance are the tools for that.
 */
class WorldTools
{
    public const OLD = '.old-';

    public function __construct(private DaemonFileRepository $files) {}

    /** A folder name that is a plain world folder: letters, digits, dots, dashes, underscores. */
    public static function validFolder(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_. -]{0,63}$/', $name) === 1 && !str_contains($name, '..');
    }

    /** @return list<string> why $folder can't be reset on this network, empty when it can */
    public static function resetProblems(Network $network, string $folder): array
    {
        $problems = [];
        if (!self::validFolder($folder)) {
            $problems[] = 'Not a world folder name.';
        }
        if ($folder === ($network->world ?: 'world')) {
            $problems[] = 'This is the sharded world: every shard holds the only current copy of its own area, so it can\'t be reset or replaced from here. Restore a network backup, or use Rebalance shards.';
        }
        if (str_contains($folder, self::OLD)) {
            $problems[] = 'That is an old copy already.';
        }

        return $problems;
    }

    /**
     * World folders on the shards: [folder => [shard names]] and old copies [folder => [shard names]].
     *
     * @return array{worlds: array<string, list<string>>, old: array<string, list<string>>}
     */
    public function folders(Network $network): array
    {
        $worlds = [];
        $old = [];
        foreach ($network->loadMissing('members.server')->membersWithRole(MemberRole::Shard) as $member) {
            $server = $member->server;
            $label = $member->shard_name ?: $server->name;
            $entries = rescue(fn () => $this->files->setServer($server)->getDirectory('/'), [], false);
            $count = 0;
            foreach ($entries as $e) {
                $name = (string) ($e['name'] ?? '');
                if (!($e['directory'] ?? false) || !self::validFolder($name)) {
                    continue;
                }
                if (str_contains($name, self::OLD)) {
                    $old[$name][] = $label;

                    continue;
                }
                $inside = ($count++ < 16) ? rescue(fn () => collect($this->files->setServer($server)->getDirectory($name))->pluck('name')->all(), [], false) : [];
                if (in_array('level.dat', $inside, true) || in_array('region', $inside, true)) {
                    $worlds[$name][] = $label;
                }
            }
        }
        ksort($worlds);
        ksort($old);

        return ['worlds' => $worlds, 'old' => $old];
    }

    /** @return Server|null the shard's server by its name */
    public static function shard(Network $network, string $label): ?Server
    {
        return $network->loadMissing('members.server')->membersWithRole(MemberRole::Shard)->first(fn ($m) => ($m->shard_name ?: $m->server->name) === $label)?->server;
    }

    public function rename(Server $server, string $from, string $to): void
    {
        $this->files->setServer($server)->renameFiles('/', [['from' => $from, 'to' => $to]]);
    }

    public function delete(Server $server, string $folder): void
    {
        $this->files->setServer($server)->deleteFiles('/', [$folder]);
    }

    public function exists(Server $server, string $folder): bool
    {
        return collect(rescue(fn () => $this->files->setServer($server)->getDirectory('/'), [], false))->contains(fn ($e) => ($e['name'] ?? '') === $folder && ($e['directory'] ?? false));
    }
}
