<?php

namespace Ginjer\Network\Services\Plugins;

use Ginjer\Network\Services\Health\CrashAnalyzer;

/**
 * What a server's latest.log says about its plugins: errors and warnings per plugin, plugins that
 * failed to start, and how often the server fell behind.
 *
 * The message shapes are Paper's own (checked against its source): "Could not pass event X to
 * Name vVersion", "Error occurred while enabling Name vVersion (Is it up to date?)", "Task #N
 * for Name vVersion generated an exception", and plugin loggers' "[Name] message" prefix.
 */
final class LogScan
{
    /**
     * @param  list<string>  $plugins  plugin names
     * @return array{errors: array<string, array{count: int, first: string}>, warnings: array<string, int>, enable_failed: array<string, string>, behind: int, unattributed_errors: int}
     */
    public static function scan(string $log, array $plugins): array
    {
        $log = preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', str_replace("\r", '', $log));
        $byLower = [];
        foreach ($plugins as $name) {
            $byLower[strtolower($name)] = $name;
        }

        $out = ['errors' => [], 'warnings' => [], 'enable_failed' => [], 'behind' => 0, 'unattributed_errors' => 0];
        $incident = null; // [level, first line, extra lines]
        $flush = function () use (&$incident, &$out, $byLower, $plugins) {
            if ($incident === null) {
                return;
            }
            [$level, $message, $trace] = $incident;
            $incident = null;
            $plugin = self::attribute($message, $trace, $byLower, $plugins);
            if ($plugin === null) {
                if ($level === 'ERROR') {
                    $out['unattributed_errors']++;
                }

                return;
            }
            if ($level === 'ERROR') {
                $out['errors'][$plugin] ??= ['count' => 0, 'first' => mb_strimwidth(trim($message), 0, 220, '…')];
                $out['errors'][$plugin]['count']++;
                if (preg_match('/Error occurred (?:\(in the plugin loader\) )?while enabling ([\w.-]+) v?\S* \(Is it up to date\?\)/', $message, $m) && isset($byLower[strtolower($m[1])])) {
                    $out['enable_failed'][$byLower[strtolower($m[1])]] ??= self::exception($trace) ?? 'it threw an error while starting';
                }
            } else {
                $out['warnings'][$plugin] = ($out['warnings'][$plugin] ?? 0) + 1;
            }
        };

        foreach (explode("\n", $log) as $line) {
            if (preg_match('/^\[\d{2}:\d{2}:\d{2} (ERROR|WARN)\]: (.*)$/', $line, $m)) {
                $flush();
                if (str_starts_with($m[2], "Can't keep up!")) {
                    $out['behind']++;

                    continue;
                }
                $incident = [$m[1], $m[2], []];
            } elseif (preg_match('/^\[\d{2}:\d{2}:\d{2} \w+\]/', $line)) {
                $flush(); // an INFO line ends the incident
            } elseif ($incident !== null && trim($line) !== '' && count($incident[2]) < 40) {
                $incident[2][] = $line;
            }
        }
        $flush();

        return $out;
    }

    /** @param  array<string, string>  $byLower */
    private static function attribute(string $message, array $trace, array $byLower, array $plugins): ?string
    {
        // "[PluginName] something went wrong"
        if (preg_match('/^\[([^\]]+)\] /', $message, $m) && isset($byLower[strtolower($m[1])])) {
            return $byLower[strtolower($m[1])];
        }
        foreach ([
            '/Could not pass event \w+ to ([\w.-]+) v/',
            '/Error occurred (?:\(in the plugin loader\) )?while (?:enabling|disabling) ([\w.-]+) v/',
            '/Task #\d+ for ([\w.-]+) v\S* generated an exception/',
            '/Plugin ([\w.-]+) v\S* generated an exception while executing task/',
        ] as $pattern) {
            if (preg_match($pattern, $message, $m) && isset($byLower[strtolower($m[1])])) {
                return $byLower[strtolower($m[1])];
            }
        }

        // the first frame that isn't the server's own
        return CrashAnalyzer::pluginFor(CrashAnalyzer::frames($trace), array_values($plugins));
    }

    /** @param  list<string>  $trace */
    private static function exception(array $trace): ?string
    {
        foreach ($trace as $line) {
            if (preg_match('/((?:[\w$]+\.)+[\w$]*(?:Exception|Error)(?::[^\n]*)?)/', $line, $m)) {
                return mb_strimwidth(trim($m[1]), 0, 200, '…');
            }
        }

        return null;
    }
}
