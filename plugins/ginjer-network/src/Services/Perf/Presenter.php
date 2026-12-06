<?php

namespace Ginjer\Network\Services\Perf;

use Illuminate\Support\HtmlString;

/** HTML for the live numbers and the suggestions, shared by the network and server pages. */
final class Presenter
{
    public const GREEN = '#22c55e';

    public const AMBER = '#f59e0b';

    public const RED = '#ef4444';

    public static function tpsColor(?float $tps): string
    {
        return $tps === null ? '#9ca3af' : ($tps >= 19.0 ? self::GREEN : ($tps >= Diagnosis::LAG_TPS ? self::AMBER : self::RED));
    }

    public static function msptColor(?float $mspt): string
    {
        return $mspt === null ? '#9ca3af' : ($mspt < Diagnosis::TIGHT_MSPT ? self::GREEN : ($mspt <= Diagnosis::LAG_MSPT ? self::AMBER : self::RED));
    }

    /** The slowest minute's average tick: past 50 ms it was behind, past 100 ms players felt it. */
    public static function slowestColor(?float $mspt): string
    {
        return $mspt === null ? '#9ca3af' : ($mspt <= Diagnosis::LAG_MSPT ? self::GREEN : ($mspt <= Diagnosis::SPIKE_MSPT ? self::AMBER : self::RED));
    }

    /** One number with its label, coloured. */
    private static function chip(string $label, string $value, string $color, ?string $hint = null): string
    {
        return '<div style="min-width:96px;padding:8px 14px;border-radius:10px;border:1px solid rgba(127,127,127,.25)"' . ($hint ? ' title="' . e($hint) . '"' : '') . '>'
            . '<div style="font-size:12px;opacity:.7">' . e($label) . '</div>'
            . '<div style="font-size:20px;font-weight:600;color:' . $color . '">' . e($value) . '</div></div>';
    }

    /**
     * The numbers of one server.
     *
     * @param  array<string, mixed>  $w  Diagnosis::window()
     */
    public static function chips(array $w): string
    {
        $n = fn (?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d);
        $html = self::chip('TPS', $n($w['tps_avg'] ?? null), self::tpsColor($w['tps_avg'] ?? null), 'Average over the last few minutes; 20 is full speed.')
            . self::chip('Tick time', $n($w['mspt_avg'] ?? null) . ($w['mspt_avg'] ?? null ? ' ms' : ''), self::msptColor($w['mspt_avg'] ?? null), 'Milliseconds per tick. Over 50 ms the server can\'t keep 20 TPS.')
            . self::chip('Slowest minute', $n($w['mspt_max'] ?? null) . ($w['mspt_max'] ?? null ? ' ms' : ''), self::slowestColor($w['mspt_max'] ?? null), 'The highest tick time of any single minute in the window.');
        foreach (['players' => 'Players', 'entities' => 'Entities', 'tile_entities' => 'Block entities', 'chunks' => 'Loaded chunks'] as $key => $label) {
            if (($w[$key] ?? null) !== null) {
                $html .= self::chip($label, number_format((int) $w[$key]), 'inherit');
            }
        }

        return '<div style="display:flex;flex-wrap:wrap;gap:10px">' . $html . '</div>';
    }

    /**
     * @param  list<array{id: string, level: string, title: string, detail: string, action: ?string}>  $suggestions
     * @param  array<string, array{0: string, 1: string}>  $links  action => [label, url]
     */
    public static function suggestions(array $suggestions, array $links): string
    {
        if ($suggestions === []) {
            return '<div style="margin-top:12px;color:' . self::GREEN . '">Nothing to suggest: it\'s keeping up with room to spare.</div>';
        }
        $colors = ['danger' => self::RED, 'warning' => self::AMBER, 'info' => '#60a5fa'];
        $html = '';
        foreach ($suggestions as $s) {
            $link = $s['action'] !== null ? ($links[$s['action']] ?? null) : null;
            $html .= '<div style="margin-top:10px;padding:10px 14px;border-radius:10px;border-left:4px solid ' . ($colors[$s['level']] ?? '#9ca3af') . ';background:rgba(127,127,127,.08)">'
                . '<div style="font-weight:600">' . e($s['title']) . '</div><div style="opacity:.85;font-size:14px">' . e($s['detail']) . '</div>'
                . ($link ? '<div style="margin-top:6px"><a href="' . e($link[1]) . '" style="text-decoration:underline;font-weight:500">' . e($link[0]) . '</a></div>' : '')
                . '</div>';
        }

        return $html;
    }

    public static function html(string $inner): HtmlString
    {
        return new HtmlString($inner);
    }
}
