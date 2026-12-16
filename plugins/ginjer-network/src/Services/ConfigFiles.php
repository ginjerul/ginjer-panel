<?php

namespace Ginjer\Network\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Throwable;

/**
 * The xc and xv config files on a server: lists them (one folder per schema, plus presets/),
 * reads and writes one. Only toml files under plugins/xc/ and plugins/xv/ are touched.
 */
class ConfigFiles
{
    /** Biggest config file the editor opens, in bytes. */
    public const MAX_SIZE = 1_000_000;

    public function __construct(private DaemonFileRepository $files, private ConfigSchemas $schemas) {}

    /** Whether a path is one this service may read or write. */
    public static function valid(string $path): bool
    {
        return (bool) preg_match('#^plugins/(xc|xv)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.toml$#', $path) && !str_contains($path, '..');
    }

    /**
     * Every config file, grouped by what it configures: group title => [path => file name].
     *
     * @return array<string, array<string, string>>
     */
    public function list(Server $server): array
    {
        $repo = $this->files->setServer($server);
        $out = [];
        $seen = [];
        $dirs = [];
        foreach ($this->schemas->folders() as $f) {
            if ($f['folder'] === '') {
                $dirs[] = [$f['dir'], $f['plugin'] . ' config.toml', true];

                continue;
            }
            $dirs[] = [$f['dir'], $f['plugin'] . ' ' . strtolower($f['title']), false];
            $dirs[] = [$f['dir'] . '/presets', $f['plugin'] . ' ' . strtolower($f['title']) . ' presets', false];
        }
        foreach (['xc', 'xv'] as $plugin) {
            $dirs[] = ["plugins/$plugin/presets", "$plugin presets (shared)", false];
        }
        foreach ($dirs as [$dir, $title, $single]) {
            try {
                $entries = $repo->getDirectory($dir);
            } catch (Throwable) {
                continue; // the folder doesn't exist on this server
            }
            foreach ((array) $entries as $e) {
                $name = (string) ($e['name'] ?? '');
                $isFile = (bool) ($e['file'] ?? !($e['directory'] ?? false));
                if (!$isFile || !str_ends_with(strtolower($name), '.toml')) {
                    continue;
                }
                $path = $dir . '/' . $name;
                if (($single && $name !== 'config.toml') || isset($seen[$path]) || !self::valid($path)) {
                    continue;
                }
                $seen[$path] = true;
                $out[$title][$path] = $name;
            }
        }
        foreach ($out as &$group) {
            ksort($group, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $out;
    }

    public function read(Server $server, string $path): string
    {
        $this->check($path);

        return $this->files->setServer($server)->getContent($path, self::MAX_SIZE);
    }

    public function write(Server $server, string $path, string $content): void
    {
        $this->check($path);
        $this->files->setServer($server)->putContent($path, $content);
    }

    private function check(string $path): void
    {
        if (!self::valid($path)) {
            throw new \InvalidArgumentException('Not an xc or xv config file: ' . $path);
        }
    }
}
