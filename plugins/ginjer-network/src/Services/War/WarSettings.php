<?php

namespace Ginjer\Network\Services\War;

use Ginjer\Network\Services\YamlScalarEditor;
use Symfony\Component\Yaml\Yaml;

/**
 * What war mode changes, and how to put it back.
 *
 * Only settings that exist in Reef's reef.yml (lag.dynamic-distance, lag.entity-clearer) and Nodes'
 * config.yml (maxConcurrentAttacks, maxAttacksPerTown, explodeChests) are touched. Every value is
 * read before it is changed and kept, so ending war mode puts back exactly what was there, not a
 * guess at the defaults. Comments and everything else in the files stay as they are.
 */
final class WarSettings
{
    public const DEFAULTS = [
        'min_view' => 4,            // never lower the view distance below this while it's on
        'min_simulation' => 3,
        'lower_above_mspt' => 40.0, // lower the distances sooner than Reef's 45 ms
        'raise_below_mspt' => 30.0,
        'raise_after_seconds' => 120,
        'clear_every_minutes' => 10, // dropped items, arrows and xp orbs
        'clear_warn_seconds' => 15,
        'chunk_items' => 100,
        'chunk_arrows' => 40,
        'chunk_xp' => 40,
        'clear_on_start' => true,
        'nodes_max_attacks' => null,     // maxConcurrentAttacks; null leaves it alone, 0 is no limit
        'nodes_max_attacks_per_town' => null,
        'nodes_explode_chests' => null,  // false: chests survive blasts, so no storm of dropped items
    ];

    /** @return array<string, mixed> the saved settings over the defaults, every value in range */
    public static function normalize(?array $raw): array
    {
        $s = array_replace(self::DEFAULTS, array_intersect_key($raw ?? [], self::DEFAULTS));
        $int = fn ($v, int $min, int $max, int $fallback) => is_numeric($v) ? max($min, min($max, (int) $v)) : $fallback;
        $nullableInt = fn ($v, int $min, int $max) => ($v === null || $v === '') ? null : (is_numeric($v) ? max($min, min($max, (int) $v)) : null);

        $out = [
            'min_view' => $int($s['min_view'], 2, 32, 4),
            'min_simulation' => $int($s['min_simulation'], 2, 32, 3),
            'lower_above_mspt' => is_numeric($s['lower_above_mspt']) ? (float) max(20, min(200, $s['lower_above_mspt'])) : 40.0,
            'raise_below_mspt' => is_numeric($s['raise_below_mspt']) ? (float) max(5, min(200, $s['raise_below_mspt'])) : 30.0,
            'raise_after_seconds' => $int($s['raise_after_seconds'], 10, 3600, 120),
            'clear_every_minutes' => $int($s['clear_every_minutes'], 1, 240, 10),
            'clear_warn_seconds' => $int($s['clear_warn_seconds'], 0, 120, 15),
            'chunk_items' => $int($s['chunk_items'], 10, 2000, 100),
            'chunk_arrows' => $int($s['chunk_arrows'], 10, 2000, 40),
            'chunk_xp' => $int($s['chunk_xp'], 10, 2000, 40),
            'clear_on_start' => filter_var($s['clear_on_start'], FILTER_VALIDATE_BOOLEAN),
            'nodes_max_attacks' => $nullableInt($s['nodes_max_attacks'], 0, 200),
            'nodes_max_attacks_per_town' => $nullableInt($s['nodes_max_attacks_per_town'], 0, 200),
            'nodes_explode_chests' => $s['nodes_explode_chests'] === null || $s['nodes_explode_chests'] === '' ? null : filter_var($s['nodes_explode_chests'], FILTER_VALIDATE_BOOLEAN),
        ];
        // raising must happen below lowering, or the distances would flip back and forth
        if ($out['raise_below_mspt'] >= $out['lower_above_mspt']) {
            $out['raise_below_mspt'] = max(5.0, $out['lower_above_mspt'] - 10);
        }

        return $out;
    }

    /** @return array<string, bool|int|float> reef.yml path => value */
    public static function reefChanges(array $s): array
    {
        $s = self::normalize($s);

        return [
            'lag.dynamic-distance.enabled' => true,
            'lag.dynamic-distance.min-view-distance' => $s['min_view'],
            'lag.dynamic-distance.min-simulation-distance' => $s['min_simulation'],
            'lag.dynamic-distance.lower-above-mspt' => $s['lower_above_mspt'],
            'lag.dynamic-distance.raise-below-mspt' => $s['raise_below_mspt'],
            'lag.dynamic-distance.raise-after-seconds' => $s['raise_after_seconds'],
            'lag.entity-clearer.scheduled.enabled' => true,
            'lag.entity-clearer.scheduled.every-minutes' => $s['clear_every_minutes'],
            'lag.entity-clearer.scheduled.warn-seconds' => $s['clear_warn_seconds'],
            'lag.entity-clearer.chunk-limits.enabled' => true,
            'lag.entity-clearer.chunk-limits.items' => $s['chunk_items'],
            'lag.entity-clearer.chunk-limits.arrows' => $s['chunk_arrows'],
            'lag.entity-clearer.chunk-limits.xp' => $s['chunk_xp'],
        ];
    }

    /** @return array<string, bool|int> Nodes config.yml key => value, only what was asked for */
    public static function nodesChanges(array $s): array
    {
        $s = self::normalize($s);
        $out = [];
        foreach (['maxConcurrentAttacks' => 'nodes_max_attacks', 'maxAttacksPerTown' => 'nodes_max_attacks_per_town', 'explodeChests' => 'nodes_explode_chests'] as $key => $setting) {
            if ($s[$setting] !== null) {
                $out[$key] = $s[$setting];
            }
        }

        return $out;
    }

    /**
     * Sets the values in a YAML file and returns what they were.
     *
     * @param  array<string, bool|int|float>  $changes
     * @return array{content: string, saved: array<string, bool|int|string|array{float: string}>, missing: list<string>}
     */
    public static function apply(string $yaml, array $changes): array
    {
        $parsed = self::parse($yaml);
        $editor = new YamlScalarEditor($yaml);
        $saved = [];
        foreach ($changes as $path => $value) {
            $old = self::get($parsed, $path);
            if (is_float($old)) {
                // a float kept as text: stored as JSON, 45.0 would come back as 45
                $saved[$path] = ['float' => Yaml::dump($old)];
            } elseif (is_scalar($old)) {
                $saved[$path] = $old;
            }
            $editor->set($path, $value);
        }

        return ['content' => $editor->content(), 'saved' => $saved, 'missing' => $editor->missing()];
    }

    /**
     * Puts saved values back.
     *
     * @param  array<string, bool|int|string|array{float: string}>  $saved
     * @return array{content: string, missing: list<string>}
     */
    public static function restore(string $yaml, array $saved): array
    {
        $editor = new YamlScalarEditor($yaml);
        foreach ($saved as $path => $value) {
            $editor->set($path, is_array($value) ? (float) ($value['float'] ?? 0) : $value);
        }

        return ['content' => $editor->content(), 'missing' => $editor->missing()];
    }

    /** @return array<string, mixed> */
    private static function parse(string $yaml): array
    {
        try {
            $parsed = Yaml::parse($yaml);

            return is_array($parsed) ? $parsed : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private static function get(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return null;
            }
            $data = $data[$part];
        }

        return $data;
    }
}
