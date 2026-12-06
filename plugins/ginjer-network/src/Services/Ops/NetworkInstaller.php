<?php

namespace Ginjer\Network\Services\Ops;

use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Plugins\ServerAdvisor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds plugins on Modrinth and installs one on every shard of a network (and on the proxy, from
 * its Velocity build, when asked). A server that already has it is left alone. The files are
 * downloaded by each server's Wings, built for that server's Minecraft version.
 *
 * (The search and version answers are read the way Modrinth documents them; this sandbox can't
 * reach api.modrinth.com, so the shapes are checked against fakes, not the live API.)
 */
class NetworkInstaller
{
    public function __construct(private ServerTools $tools, private ServerAdvisor $advisor) {}

    /**
     * Modrinth's search, for anything that runs on a Paper server (plugins show up there as
     * plugins or as mods, so the type isn't filtered).
     *
     * @return list<array{slug: string, title: string, description: string, downloads: int, author: string, velocity: bool}>
     */
    public function search(string $query, ?string $minecraft = null): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        return Cache::remember('ginjer-network:modrinth-search:' . sha1($query . '|' . $minecraft), 300, function () use ($query, $minecraft) {
            $facets = [['categories:paper', 'categories:spigot', 'categories:bukkit', 'categories:purpur', 'categories:folia', 'categories:velocity']];
            if ($minecraft !== null) {
                $facets[] = ["versions:$minecraft"];
            }
            $hits = Http::asJson()->timeout(10)->withHeaders(['User-Agent' => 'ginjer-network'])
                ->get('https://api.modrinth.com/v2/search', ['query' => $query, 'limit' => 12, 'index' => 'relevance', 'facets' => json_encode($facets)])
                ->throw()->json('hits') ?? [];

            return array_values(array_map(fn ($h) => [
                'slug' => (string) ($h['slug'] ?? $h['project_id'] ?? ''),
                'title' => (string) ($h['title'] ?? ''),
                'description' => mb_strimwidth((string) ($h['description'] ?? ''), 0, 200, '…'),
                'downloads' => (int) ($h['downloads'] ?? 0),
                'author' => (string) ($h['author'] ?? ''),
                'velocity' => in_array('velocity', (array) ($h['categories'] ?? []), true) || in_array('velocity', (array) ($h['display_categories'] ?? []), true),
            ], array_filter($hits, fn ($h) => preg_match('/^[\w-]{2,64}$/', (string) ($h['slug'] ?? '')) === 1)));
        });
    }

    /** Lower-case letters and digits: "Chest Shop", "chestshop" and "ChestShop-3" agree. */
    public static function key(string $name): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]/', '', preg_replace('/([-_ ]v?\d.*)?$/', '', $name)));
    }

    /**
     * Installs $project on every shard, and on the proxy when asked.
     *
     * @return array{installed: list<string>, skipped: list<string>, failed: list<string>}
     */
    public function install(Network $network, string $project, string $title, bool $alsoProxy = false): array
    {
        if (!preg_match('/^[\w-]{2,64}$/', $project)) {
            throw new \InvalidArgumentException('Not a Modrinth project name.');
        }
        $installed = [];
        $skipped = [];
        $failed = [];
        $names = array_filter([self::key($project), self::key($title)]);

        foreach ($network->loadMissing('members.server')->members as $member) {
            $isProxy = $member->role === MemberRole::Proxy;
            if (!($member->role === MemberRole::Shard || ($isProxy && $alsoProxy))) {
                continue;
            }
            $label = $isProxy ? 'proxy' : ($member->shard_name ?: $member->server->name);
            $server = $member->server;
            try {
                if ($this->has($server, $names)) {
                    $skipped[] = "$label: already has it";

                    continue;
                }
                $file = $this->tools->installFromModrinth($server, $project, $isProxy ? ['velocity'] : ['paper', 'spigot', 'bukkit']);
                $installed[] = "$label ($file)";
            } catch (Throwable $exception) {
                $failed[] = "$label: {$exception->getMessage()}";
            }
        }

        return ['installed' => $installed, 'skipped' => $skipped, 'failed' => $failed];
    }

    /** Whether the server has a plugin by one of these names, switched on or off. @param list<string> $keys */
    private function has(\App\Models\Server $server, array $keys): bool
    {
        foreach ($this->advisor->inventory($server) as $plugin) {
            if (in_array(self::key($plugin['name']), $keys, true) || in_array(self::key(preg_replace('/\.jar(\.disabled)?$/i', '', $plugin['file'])), $keys, true)) {
                return true;
            }
        }

        return false;
    }
}
