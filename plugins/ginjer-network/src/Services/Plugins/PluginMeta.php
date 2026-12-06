<?php

namespace Ginjer\Network\Services\Plugins;

use Symfony\Component\Yaml\Yaml;
use Throwable;
use ZipArchive;

/**
 * What a plugin jar says about itself, from its plugin.yml (or Paper's paper-plugin.yml):
 * name, version, api-version, what it needs. The plugin's data folder is plugins/<name>.
 */
final class PluginMeta
{
    /**
     * @return array{name: string, version: string, api: ?string, main: string, depend: list<string>, softdepend: list<string>, authors: list<string>}|null
     *         null when the jar has no readable descriptor
     */
    public static function fromJar(string $bytes): ?array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ginjer-meta');
        try {
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                return null;
            }
            $paper = $zip->getFromName('paper-plugin.yml') ?: null;
            $spigot = $zip->getFromName('plugin.yml') ?: null;
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        return self::parse($paper, $spigot);
    }

    /** @return array{name: string, version: string, api: ?string, main: string, depend: list<string>, softdepend: list<string>, authors: list<string>}|null */
    public static function parse(?string $paperYaml, ?string $pluginYaml): ?array
    {
        $paper = self::yaml($paperYaml);
        $spigot = self::yaml($pluginYaml);
        $main = $paper ?? $spigot;
        if ($main === null || !isset($main['name'])) {
            return null;
        }

        $depend = self::names($spigot['depend'] ?? []);
        $soft = self::names($spigot['softdepend'] ?? []);
        // paper-plugin.yml: dependencies.server.<Name>: {load: BEFORE|AFTER|OMIT, required: bool}
        foreach ((array) ($paper['dependencies']['server'] ?? []) as $name => $info) {
            if (is_array($info) && ($info['required'] ?? true)) {
                $depend[] = (string) $name;
            } else {
                $soft[] = (string) $name;
            }
        }
        $api = $main['api-version'] ?? $spigot['api-version'] ?? null;

        return [
            'name' => trim((string) $main['name']),
            'version' => trim((string) ($main['version'] ?? '')),
            'api' => $api === null ? null : trim((string) $api),
            'main' => trim((string) ($main['main'] ?? '')),
            'depend' => array_values(array_unique($depend)),
            'softdepend' => array_values(array_unique($soft)),
            'authors' => self::names($main['authors'] ?? ($main['author'] ?? [])),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function yaml(?string $text): ?array
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        try {
            $data = Yaml::parse($text);
        } catch (Throwable) {
            // plugin.yml files with tabs or odd quoting: read name and version by hand
            $data = [];
            foreach (['name', 'version', 'main', 'api-version'] as $key) {
                if (preg_match('/^' . preg_quote($key, '/') . ':\s*[\'"]?([^\'"\r\n#]+)/m', $text, $m)) {
                    $data[$key] = trim($m[1]);
                }
            }
        }

        return is_array($data) ? $data : null;
    }

    /** @return list<string> */
    private static function names(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];

        return array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $list), fn ($v) => $v !== ''));
    }

    /** Whether an api-version is from before the 1.13 flattening, or missing: Paper then loads its legacy support. */
    public static function isLegacyApi(?string $api): bool
    {
        if ($api === null || $api === '') {
            return true;
        }
        if (!preg_match('/^(\d+)\.(\d+)/', $api, $m)) {
            return false;
        }

        return (int) $m[1] === 1 && (int) $m[2] < 13;
    }

    /** "1.21.11" or "1.22": is the plugin's api-version newer than the server's Minecraft version (Paper then refuses to load it)? */
    public static function apiNewerThan(?string $api, ?string $minecraft): bool
    {
        if ($api === null || $minecraft === null || !preg_match('/^(\d+)\.(\d+)/', $api, $a) || !preg_match('/^(\d+)\.(\d+)/', $minecraft, $m)) {
            return false;
        }

        return [(int) $a[1], (int) $a[2]] > [(int) $m[1], (int) $m[2]];
    }
}
