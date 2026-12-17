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
     * Lists plugins/xc and plugins/xv once, then only the folders that exist there.
     *
     * @return array<string, array<string, string>>
     */
    public function list(Server $server): array
    {
        $repo = $this->files->setServer($server);
        $out = [];
        foreach (['xc', 'xv'] as $plugin) {
            $root = "plugins/$plugin";
            $top = $this->entries($repo, $root);
            if ($top === null) {
                continue; // the plugin isn't installed or has no folder yet
            }
            if (in_array('config.toml', $top['files'], true)) {
                $out["$plugin config.toml"]["$root/config.toml"] = 'config.toml';
            }
            foreach ($this->schemas->folders() as $f) {
                if ($f['plugin'] !== $plugin || $f['folder'] === '' || !in_array($f['folder'], $top['dirs'], true)) {
                    continue;
                }
                $dir = $f['dir'];
                $title = $plugin . ' ' . strtolower($f['title']);
                $inside = $this->entries($repo, $dir);
                $this->add($out, $title, $dir, $inside['files'] ?? []);
                if (in_array('presets', $inside['dirs'] ?? [], true)) {
                    $this->add($out, $title . ' presets', $dir . '/presets', $this->entries($repo, $dir . '/presets')['files'] ?? []);
                }
            }
            if (in_array('presets', $top['dirs'], true)) {
                $this->add($out, "$plugin presets (shared)", "$root/presets", $this->entries($repo, "$root/presets")['files'] ?? []);
            }
        }
        foreach ($out as &$group) {
            ksort($group, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $out;
    }

    /** @param  list<string>  $files */
    private function add(array &$out, string $title, string $dir, array $files): void
    {
        foreach ($files as $name) {
            $path = $dir . '/' . $name;
            if (str_ends_with(strtolower($name), '.toml') && self::valid($path)) {
                $out[$title][$path] = $name;
            }
        }
    }

    /** @return ?array{files: list<string>, dirs: list<string>} null if the folder can't be listed */
    private function entries(DaemonFileRepository $repo, string $dir): ?array
    {
        try {
            $entries = (array) $repo->getDirectory($dir);
        } catch (Throwable) {
            return null;
        }
        $files = $dirs = [];
        foreach ($entries as $e) {
            $name = (string) ($e['name'] ?? '');
            if ($name === '') {
                continue;
            }
            if ((bool) ($e['file'] ?? !($e['directory'] ?? false))) {
                $files[] = $name;
            } else {
                $dirs[] = $name;
            }
        }

        return ['files' => $files, 'dirs' => $dirs];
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

    /** Where the text from before the latest save is kept: next to the file, not ending in .toml so nothing loads it. */
    public static function backupPath(string $path): string
    {
        return $path . '.bak';
    }

    /** The text the file had before its latest save, or null if there is none. */
    public function readBackup(Server $server, string $path): ?string
    {
        $this->check($path);
        try {
            return $this->files->setServer($server)->getContent(self::backupPath($path), self::MAX_SIZE);
        } catch (Throwable) {
            return null;
        }
    }

    /** Keeps `$content` (the file as it was) as the backup. Throws if it can't be written. */
    public function backup(Server $server, string $path, string $content): void
    {
        $this->check($path);
        $this->files->setServer($server)->putContent(self::backupPath($path), $content);
    }

    private function check(string $path): void
    {
        if (!self::valid($path)) {
            throw new \InvalidArgumentException('Not an xc or xv config file: ' . $path);
        }
    }
}
