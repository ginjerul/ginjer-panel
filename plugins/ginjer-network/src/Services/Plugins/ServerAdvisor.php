<?php

namespace Ginjer\Network\Services\Plugins;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Jobs\CheckPluginUpdates;
use Ginjer\Network\Models\NetworkMember;
use Ginjer\Network\Services\Ops\Console;
use Ginjer\Network\Services\Ops\PluginUpdates;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The plugin advisor on a real server: reads its plugins, log, config files and (when asked) a
 * spark profile through Wings, and hands them to Advisor, ConfigHints and SparkProfile.
 */
class ServerAdvisor
{
    public const PROFILE_DIR = 'plugins/spark';

    /** A jar bigger than this isn't read for its descriptor (the name comes from the file). */
    public const MAX_JAR = 40 * 1024 * 1024;

    public const MAX_LOG = 16 * 1024 * 1024;

    public const MAX_CONFIG = 512 * 1024;

    public const MAX_PROFILE = 48 * 1024 * 1024;

    public function __construct(private DaemonFileRepository $files, private PluginUpdates $updates) {}

    public static function cacheKey(Server $server): string
    {
        return "ginjer-network:advisor:{$server->id}";
    }

    /** @return array<string, mixed>|null the last analysis, kept for a week */
    public static function latest(Server $server): ?array
    {
        return Cache::get(self::cacheKey($server));
    }

    public static function forget(Server $server): void
    {
        Cache::forget(self::cacheKey($server));
    }

    /**
     * @return list<array{name: string, file: string, enabled: bool, version: string, api: ?string, depend: list<string>, softdepend: list<string>, size: int}>
     */
    public function inventory(Server $server): array
    {
        $out = [];
        $entries = rescue(fn () => $this->files->setServer($server)->getDirectory('plugins'), [], false);
        foreach ($entries as $e) {
            $file = (string) ($e['name'] ?? '');
            if (!($e['file'] ?? false) || !preg_match('/^(.+\.jar)(\.disabled)?$/i', $file, $m)) {
                continue;
            }
            $size = (int) ($e['size'] ?? 0);
            $meta = $size <= self::MAX_JAR
                ? Cache::remember("ginjer-network:meta:{$server->uuid}:$file:$size", now()->addDay(), function () use ($server, $file) {
                    try {
                        return PluginMeta::fromJar((string) $this->files->setServer($server)->getContent('plugins/' . $file, self::MAX_JAR)) ?? false;
                    } catch (Throwable) {
                        return false;
                    }
                })
                : false;
            $out[] = [
                'name' => $meta ? $meta['name'] : preg_replace('/([-_ ]v?\d.*)?\.jar$/i', '', $m[1]),
                'file' => $file,
                'enabled' => !isset($m[2]),
                'version' => $meta ? $meta['version'] : '',
                'api' => $meta ? $meta['api'] : null,
                'depend' => $meta ? $meta['depend'] : [],
                'softdepend' => $meta ? $meta['softdepend'] : [],
                'size' => $size,
                'described' => (bool) $meta, // false: no readable plugin.yml, so nothing is said about its api-version
            ];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * The whole picture. $profile comes from profile() when one was recorded; otherwise the
     * last profile's analysis is reused for a day, so a quick re-check doesn't forget it.
     *
     * @return array<string, mixed>
     */
    public function analyze(Server $server, ?array $profile = null): array
    {
        $inventory = $this->inventory($server);
        $names = array_column($inventory, 'name');
        $log = rescue(fn () => (string) $this->files->setServer($server)->getContent('logs/latest.log', self::MAX_LOG), '', false);
        $scan = LogScan::scan($log, $names);

        $previous = self::latest($server);
        $profile ??= isset($previous['profile']['recorded']) && now()->subDay()->lt(\Illuminate\Support\Carbon::parse($previous['profile']['recorded'])) ? $previous['profile'] : null;

        $hints = $this->hints($server, $inventory);
        $rules = [];
        foreach ($hints as $h) {
            if ($h['suggest'] !== null && $h['value'] !== $h['suggest']) {
                $rules[strtolower($h['plugin'])][] = $h['key'];
            }
        }

        $mc = $this->updates->minecraftVersion($server);
        $reef = $this->exists($server, 'reef.yml');
        $member = NetworkMember::where('server_id', $server->id)->first();
        $updates = [];
        if ($member) {
            foreach (Cache::get(CheckPluginUpdates::key($member->network_id))['rows'] ?? [] as $row) {
                $updates[$row['file']] = ['latest' => $row['latest'], 'status' => $row['status']];
            }
        }

        $findings = Advisor::advise($inventory, $scan, $profile, [
            'mc' => $mc, 'reef' => $reef, 'updates' => $updates, 'rules' => $rules,
        ]);

        $result = [
            'generated' => now()->toIso8601String(),
            'minecraft' => $mc,
            'plugins' => $inventory,
            'findings' => $findings,
            'hints' => $hints,
            'profile' => $profile,
            'log' => ['behind' => $scan['behind'], 'errors' => array_map(fn ($e) => $e['count'], $scan['errors']), 'enable_failed' => $scan['enable_failed']],
        ];
        Cache::put(self::cacheKey($server), $result, now()->addDays(7));

        return $result;
    }

    /**
     * The settings each enabled plugin's config.yml flags as performance-related.
     *
     * @param  list<array{name: string, file: string, enabled: bool}>  $inventory
     * @return list<array{plugin: string, path: string, key: string, value: string, comment: string, suggest: ?string}>
     */
    public function hints(Server $server, array $inventory): array
    {
        $out = [];
        foreach ($inventory as $p) {
            if (!$p['enabled'] || preg_match(Advisor::PROTECTED, $p['name']) || !preg_match('/^[\w .-]+$/', $p['name'])) {
                continue;
            }
            $path = "plugins/{$p['name']}/config.yml";
            try {
                $yaml = (string) $this->files->setServer($server)->getContent($path, self::MAX_CONFIG);
            } catch (Throwable) {
                continue; // no config.yml (or too big): nothing to read
            }
            foreach (ConfigHints::scan($yaml) as $h) {
                $out[] = ['plugin' => $p['name'], 'path' => $path] + $h;
            }
        }

        return $out;
    }

    /**
     * Records a profile of the server thread and reads it: starts spark, waits for the file it
     * writes (found by comparing the folder before and after, not by dates), parses it and deletes
     * it. Needs spark. @return array<string, mixed>
     */
    public function profile(Server $server, int $seconds = 120): array
    {
        $before = $this->profileFiles($server);
        $logBefore = strlen(rescue(fn () => (string) $this->files->setServer($server)->getContent('logs/latest.log', self::MAX_LOG), '', false));
        Console::run($server, "spark profiler start --timeout $seconds --save-to-file");

        // spark answers "Profiler is already running!" and writes nothing (the automatic profile that
        // goes with a lag alert may be the one running): say so now instead of waiting for a file
        ServerLifecycle::sleep(3);
        $logAfter = rescue(fn () => (string) $this->files->setServer($server)->getContent('logs/latest.log', self::MAX_LOG), '', false);
        if (str_contains(substr($logAfter, $logBefore), 'Profiler is already running')) {
            throw new \RuntimeException('spark is already running a profile (the automatic one that goes with a lag alert, or one someone started). Try again in a minute or two.');
        }

        $new = null;
        for ($waited = 0; $waited <= $seconds + 90; $waited += 5) {
            ServerLifecycle::sleep(5);
            $new = array_values(array_diff($this->profileFiles($server), $before))[0] ?? null;
            if ($new !== null) {
                break; // spark writes the file when the profile is finished
            }
        }
        if ($new === null) {
            throw new \RuntimeException('spark didn\'t write a profile. Is it installed and loaded (restart after installing it), and is the server running?');
        }
        ServerLifecycle::sleep(2); // let it finish writing
        $bytes = (string) $this->files->setServer($server)->getContent(self::PROFILE_DIR . '/' . $new, self::MAX_PROFILE);
        $analysis = SparkProfile::analyze($bytes);
        rescue(fn () => $this->files->setServer($server)->deleteFiles('/' . self::PROFILE_DIR, [$new]), report: false);
        if ($analysis === null) {
            throw new \RuntimeException("$new isn't a spark profile this panel can read.");
        }

        return $analysis + ['recorded' => now()->toIso8601String(), 'requested_seconds' => $seconds];
    }

    /** @return list<string> */
    private function profileFiles(Server $server): array
    {
        $entries = rescue(fn () => $this->files->setServer($server)->getDirectory(self::PROFILE_DIR), [], false);

        return collect($entries)->pluck('name')->filter(fn ($n) => preg_match('/^profile-.*\.sparkprofile$/', (string) $n))->values()->all();
    }

    private function exists(Server $server, string $file): bool
    {
        try {
            $this->files->setServer($server)->getContent($file, 1024 * 1024);

            return true;
        } catch (FileNotFoundException) {
            return false;
        } catch (Throwable) {
            return false;
        }
    }
}
