<?php

namespace Ginjer\Network\Services\Plugins;

/**
 * Reads a spark profile file (what "/spark profiler ... --save-to-file" writes to
 * plugins/spark/profile-*.sparkprofile: the raw protobuf of spark's SamplerData) and works out how
 * much of the server thread's time each plugin used.
 *
 * Layout (spark.proto, spark_sampler.proto): SamplerData { metadata = 1, threads = 2,
 * class_sources = 3 (class name -> plugin name) }. A ThreadNode has a flat list of StackTraceNodes
 * (children = 3) and the indexes of its top ones (children_refs = 5); every StackTraceNode lists
 * the indexes of its own children (children_refs = 9). Times are milliseconds, one value per time
 * window; a node's time includes its children's.
 *
 * Attribution: a node's own time (its total minus its children's) goes to the nearest frame at or
 * above it whose class belongs to a plugin. So a plugin that waits on a database is charged for
 * the wait, and the server's own code that merely calls the plugin is not.
 */
final class SparkProfile
{
    public const SERVER_THREAD = 'Server thread';

    /** @return array<string, mixed>|null null when this isn't a spark profile */
    public static function analyze(string $bytes): ?array
    {
        if (str_starts_with($bytes, "\x1f\x8b")) { // the copy uploaded to bytebin is gzipped
            $bytes = @gzdecode($bytes);
            if ($bytes === false) {
                return null;
            }
        }

        $meta = null;
        $threads = []; // name => [start, length, total]
        $sources = [];
        foreach (ProtoReader::fields($bytes) as [$field, $wire, $value]) {
            if ($wire !== 2) {
                continue;
            }
            if ($field === 1) {
                $meta = self::metadata($bytes, $value);
            } elseif ($field === 2) {
                [$start, $length] = ProtoReader::span($value);
                $head = self::threadHead($bytes, $start, $length);
                $threads[] = ['name' => $head['name'], 'start' => $start, 'length' => $length, 'total' => $head['total']];
            } elseif ($field === 3) {
                [$class, $plugin] = ProtoReader::mapEntry($bytes, $value);
                if ($class !== '') {
                    $sources[$class] = $plugin;
                }
            }
        }
        if ($threads === [] || $meta === null) {
            return null;
        }

        $thread = self::pickThread($threads);
        $tree = self::tree($bytes, $thread['start'], $thread['length']);
        $attributed = self::attribute($tree, $sources);

        $total = $thread['total'] > 0 ? $thread['total'] : $tree['root_total'];
        $ticks = $meta['ticks'];
        $plugins = [];
        foreach ($attributed['plugins'] as $name => $row) {
            $plugins[$name] = [
                'ms' => round($row['ms'], 2),
                'share' => $total > 0 ? round($row['ms'] / $total, 4) : 0.0,
                'per_tick' => $ticks > 0 ? round($row['ms'] / $ticks, 3) : null,
                'hot' => $row['hot'],
            ];
        }
        uasort($plugins, fn ($a, $b) => $b['ms'] <=> $a['ms']);

        return [
            'thread' => $thread['name'],
            'seconds' => max(0, (int) round(($meta['end'] - $meta['start']) / 1000)),
            'ticks' => $ticks,
            'total_ms' => round($total, 2),
            'plugins' => $plugins,
            'tps' => $meta['tps'],
            'mspt' => $meta['mspt'],
            'players' => $meta['players'],
            'entities' => $meta['entities'],
            'platform' => $meta['platform'],
            'minecraft' => $meta['minecraft'],
        ];
    }

    /** @return array{start: int, end: int, ticks: int, tps: ?array<string, float>, mspt: ?array<string, float>, players: ?int, entities: ?int, platform: string, minecraft: ?string} */
    private static function metadata(string $b, string $value): array
    {
        [$start, $length] = ProtoReader::span($value);
        $out = ['start' => 0, 'end' => 0, 'ticks' => 0, 'tps' => null, 'mspt' => null, 'players' => null, 'entities' => null, 'platform' => '', 'minecraft' => null];
        foreach (ProtoReader::fields($b, $start, $start + $length) as [$field, $wire, $v]) {
            if ($wire === 0 && $field === 2) {
                $out['start'] = (int) $v;
            } elseif ($wire === 0 && $field === 11) {
                $out['end'] = (int) $v;
            } elseif ($wire === 0 && $field === 12) {
                $out['ticks'] = (int) $v;
            } elseif ($wire === 2 && $field === 7) { // PlatformMetadata { name = 2, version = 3, minecraft_version = 4 }
                [$s, $l] = ProtoReader::span($v);
                foreach (ProtoReader::fields($b, $s, $s + $l) as [$f, $w, $x]) {
                    if ($w === 2 && $f === 2) {
                        $out['platform'] = ProtoReader::string($b, $x);
                    } elseif ($w === 2 && $f === 4) {
                        $out['minecraft'] = ProtoReader::string($b, $x);
                    }
                }
            } elseif ($wire === 2 && $field === 8) { // PlatformStatistics
                [$s, $l] = ProtoReader::span($v);
                foreach (ProtoReader::fields($b, $s, $s + $l) as [$f, $w, $x]) {
                    if ($w === 2 && $f === 4) { // Tps { last1m = 1, last5m = 2, last15m = 3 }
                        $out['tps'] = self::doubles($b, $x, [1 => '1m', 2 => '5m', 3 => '15m']);
                    } elseif ($w === 2 && $f === 5) { // Mspt { last1m = 1, last5m = 2 }, each RollingAverageValues { mean = 1, max = 2 }
                        [$ms, $ml] = ProtoReader::span($x);
                        foreach (ProtoReader::fields($b, $ms, $ms + $ml) as [$mf, $mw, $mx]) {
                            if ($mw === 2 && $mf === 1) {
                                $values = self::doubles($b, $mx, [1 => 'mean', 2 => 'max']);
                                $out['mspt'] = ['1m_mean' => $values['mean'] ?? null, '1m_max' => $values['max'] ?? null];
                            }
                        }
                    } elseif ($w === 0 && $f === 7) {
                        $out['players'] = (int) $x;
                    } elseif ($w === 2 && $f === 8) { // WorldStatistics { total_entities = 1 }
                        [$ws, $wl] = ProtoReader::span($x);
                        foreach (ProtoReader::fields($b, $ws, $ws + $wl) as [$wf, $ww, $wx]) {
                            if ($ww === 0 && $wf === 1) {
                                $out['entities'] = (int) $wx;
                            }
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $names  field number => key
     * @return array<string, float>
     */
    private static function doubles(string $b, string $value, array $names): array
    {
        [$start, $length] = ProtoReader::span($value);
        $out = [];
        foreach (ProtoReader::fields($b, $start, $start + $length) as [$field, $wire, $v]) {
            if ($wire === 1 && isset($names[$field])) {
                $out[$names[$field]] = round((float) $v, 3);
            }
        }

        return $out;
    }

    /** @return array{name: string, total: float} a thread's name and its summed time, without reading its nodes */
    private static function threadHead(string $b, int $start, int $length): array
    {
        $name = '';
        $total = 0.0;
        foreach (ProtoReader::fields($b, $start, $start + $length) as [$field, $wire, $v]) {
            if ($field === 1 && $wire === 2) {
                $name = ProtoReader::string($b, $v);
            } elseif ($field === 4) {
                $total += array_sum(ProtoReader::repeated($b, $wire, $v, 'double'));
            }
        }

        return ['name' => $name, 'total' => $total];
    }

    /** The server thread, or failing that the busiest thread. @param list<array{name: string, start: int, length: int, total: float}> $threads */
    private static function pickThread(array $threads): array
    {
        foreach ($threads as $thread) {
            if (strcasecmp($thread['name'], self::SERVER_THREAD) === 0) {
                return $thread;
            }
        }
        usort($threads, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $threads[0];
    }

    /**
     * @return array{class: list<string>, method: list<string>, total: list<float>, refs: list<list<int>>, roots: list<int>, root_total: float}
     */
    private static function tree(string $b, int $start, int $length): array
    {
        $tree = ['class' => [], 'method' => [], 'total' => [], 'refs' => [], 'roots' => [], 'root_total' => 0.0];
        foreach (ProtoReader::fields($b, $start, $start + $length) as [$field, $wire, $v]) {
            if ($field === 3 && $wire === 2) { // StackTraceNode
                [$s, $l] = ProtoReader::span($v);
                $class = '';
                $method = '';
                $times = 0.0;
                $refs = [];
                foreach (ProtoReader::fields($b, $s, $s + $l) as [$f, $w, $x]) {
                    if ($f === 3 && $w === 2) {
                        $class = ProtoReader::string($b, $x);
                    } elseif ($f === 4 && $w === 2) {
                        $method = ProtoReader::string($b, $x);
                    } elseif ($f === 8) {
                        $times += array_sum(ProtoReader::repeated($b, $w, $x, 'double'));
                    } elseif ($f === 9) {
                        array_push($refs, ...ProtoReader::repeated($b, $w, $x, 'varint'));
                    }
                }
                $tree['class'][] = $class;
                $tree['method'][] = $method;
                $tree['total'][] = $times;
                $tree['refs'][] = $refs;
            } elseif ($field === 5) {
                array_push($tree['roots'], ...ProtoReader::repeated($b, $wire, $v, 'varint'));
            }
        }
        foreach ($tree['roots'] as $root) {
            $tree['root_total'] += $tree['total'][$root] ?? 0.0;
        }

        return $tree;
    }

    /**
     * @param  array{class: list<string>, method: list<string>, total: list<float>, refs: list<list<int>>, roots: list<int>}  $tree
     * @param  array<string, string>  $sources  class name => plugin
     * @return array{plugins: array<string, array{ms: float, hot: list<array{method: string, ms: float}>}>}
     */
    private static function attribute(array $tree, array $sources): array
    {
        $plugins = [];
        $methods = []; // plugin => "class.method" => ms
        $seen = [];
        $stack = [];
        foreach ($tree['roots'] as $root) {
            $stack[] = [$root, null];
        }
        while ($stack !== []) {
            [$i, $owner] = array_pop($stack);
            if (isset($seen[$i]) || !isset($tree['total'][$i])) {
                continue; // a loop or a bad index in a damaged file
            }
            $seen[$i] = true;
            $class = $tree['class'][$i];
            $own = $sources[$class] ?? $sources[preg_replace('/\$.*$/', '', $class)] ?? $owner;

            $children = 0.0;
            foreach ($tree['refs'][$i] as $child) {
                $children += $tree['total'][$child] ?? 0.0;
                $stack[] = [$child, $own];
            }
            $self = max(0.0, $tree['total'][$i] - $children);
            if ($own !== null && $self > 0) {
                $plugins[$own] = ($plugins[$own] ?? 0.0) + $self;
                $key = $class . '.' . $tree['method'][$i];
                $methods[$own][$key] = ($methods[$own][$key] ?? 0.0) + $self;
            }
        }

        $out = [];
        foreach ($plugins as $name => $ms) {
            arsort($methods[$name]);
            $out[$name] = ['ms' => $ms, 'hot' => array_map(fn ($k, $v) => ['method' => $k, 'ms' => round($v, 2)], array_slice(array_keys($methods[$name]), 0, 3), array_slice(array_values($methods[$name]), 0, 3))];
        }

        return ['plugins' => $out];
    }
}
