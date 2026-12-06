<?php

namespace Ginjer\Network\Services\War;

use Ginjer\Network\Services\Perf\Presenter;

/** HTML for the war page: the checklist and the live table. */
final class WarView
{
    /** @param  list<array{level: string, title: string, detail: string}>  $rows */
    public static function checklist(array $rows): string
    {
        $colors = ['ok' => Presenter::GREEN, 'warn' => Presenter::AMBER, 'bad' => Presenter::RED];
        $marks = ['ok' => '✓', 'warn' => '!', 'bad' => '✗'];
        $html = '';
        foreach ($rows as $row) {
            $c = $colors[$row['level']] ?? '#9ca3af';
            $html .= '<div style="display:flex;gap:10px;margin:6px 0"><div style="flex:none;width:22px;height:22px;border-radius:50%;background:' . $c . ';color:#fff;text-align:center;line-height:22px;font-weight:700;font-size:13px">'
                . ($marks[$row['level']] ?? '?') . '</div><div><div style="font-weight:600">' . e($row['title']) . '</div><div style="opacity:.75;font-size:13px">' . e($row['detail']) . '</div></div></div>';
        }

        return $html === '' ? '<p>Nothing to check.</p>' : $html;
    }

    /** @param  list<array<string, mixed>>  $rows from WarMode::live() */
    public static function live(array $rows): string
    {
        if ($rows === []) {
            return '<p>No shards yet.</p>';
        }
        $n = fn ($v, int $d = 0) => $v === null ? '–' : number_format((float) $v, $d);
        $cell = 'padding:6px 10px;text-align:right;border-bottom:1px solid rgba(127,127,127,.2)';
        $html = '<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:14px"><thead><tr style="text-align:right;opacity:.7">'
            . '<th style="padding:6px 10px;text-align:left">Shard</th><th style="padding:6px 10px">Players</th><th style="padding:6px 10px">TPS</th><th style="padding:6px 10px">Tick ms</th>'
            . '<th style="padding:6px 10px">Slowest tick ms</th><th style="padding:6px 10px">Entities</th><th style="padding:6px 10px">Chunks</th><th style="padding:6px 10px">View / sim</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr><td style="padding:6px 10px;border-bottom:1px solid rgba(127,127,127,.2)">' . e($r['shard']) . ($r['role'] === 'leader' ? ' <span style="opacity:.6">(leader)</span>' : '') . '</td>'
                . '<td style="' . $cell . '">' . $n($r['players']) . '</td>'
                . '<td style="' . $cell . ';color:' . Presenter::tpsColor($r['tps'] === null ? null : (float) $r['tps']) . '">' . $n($r['tps'], 1) . '</td>'
                . '<td style="' . $cell . ';color:' . Presenter::msptColor($r['mspt'] === null ? null : (float) $r['mspt']) . '">' . $n($r['mspt'], 1) . '</td>'
                . '<td style="' . $cell . ';color:' . Presenter::slowestColor($r['mspt_max'] === null ? null : (float) $r['mspt_max']) . '">' . $n($r['mspt_max'], 1) . '</td>'
                . '<td style="' . $cell . '">' . $n($r['entities']) . '</td><td style="' . $cell . '">' . $n($r['chunks']) . '</td>'
                . '<td style="' . $cell . '">' . ($r['view'] === null ? '–' : (int) $r['view'] . ' / ' . (int) $r['simulation']) . '</td></tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /**
     * @param  list<array{id: string, level: string, title: string, detail: string, changes: array<string, mixed>, link: ?string}>  $rows
     * @param  array<string, string>  $links  link name => url
     */
    public static function advice(array $rows, bool $canApply, array $links = []): string
    {
        $colors = ['danger' => Presenter::RED, 'warning' => Presenter::AMBER, 'info' => '#60a5fa'];
        $html = '';
        foreach ($rows as $r) {
            $html .= '<div style="border-left:4px solid ' . ($colors[$r['level']] ?? '#9ca3af') . ';padding:4px 12px;margin:10px 0"><div style="font-weight:600">' . e($r['title']) . '</div>'
                . '<div style="opacity:.8;font-size:13px">' . e($r['detail']) . '</div>';
            if ($r['changes'] !== [] && $canApply) {
                $html .= '<button type="button" wire:click="applySuggestion(\'' . e($r['id']) . '\')" style="margin-top:6px;padding:4px 12px;border-radius:8px;border:1px solid rgba(127,127,127,.4);font-size:13px">Use these settings</button>';
            }
            if (($r['link'] ?? null) === 'rebalance' && isset($links['rebalance'])) {
                $html .= '<div style="margin-top:6px"><a href="' . e($links['rebalance']) . '" style="text-decoration:underline;font-size:13px">Open Rebalance shards</a></div>';
            }
            $html .= '</div>';
        }

        return $html;
    }

    /** @param  list<array{started_at: string, ended_at: ?string, stats: ?array<string, mixed>}>  $wars newest first */
    public static function history(array $wars): string
    {
        if ($wars === []) {
            return '<p>No wars yet. A war is recorded each time war mode goes on and off.</p>';
        }
        $n = fn ($v, int $d = 1) => $v === null ? '–' : number_format((float) $v, $d);
        $th = 'padding:6px 10px;text-align:right';
        $td = 'padding:6px 10px;text-align:right;border-bottom:1px solid rgba(127,127,127,.2)';
        $html = '<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:14px"><thead><tr style="opacity:.7"><th style="padding:6px 10px;text-align:left">War</th>'
            . "<th style=\"$th\">Minutes</th><th style=\"$th\">Peak players</th><th style=\"$th\">Worst TPS</th><th style=\"$th\">Average TPS</th><th style=\"$th\">Worst tick ms</th><th style=\"$th\">Minutes lagging</th><th style=\"$th\">Most lag on</th></tr></thead><tbody>";
        foreach ($wars as $w) {
            $st = $w['stats'] ?? null;
            $html .= '<tr><td style="padding:6px 10px;border-bottom:1px solid rgba(127,127,127,.2)">' . e(\Illuminate\Support\Carbon::parse($w['started_at'])->format('M j, H:i')) . '</td>';
            if ($st === null) {
                $html .= '<td style="' . $td . '" colspan="7">no numbers (it ran before the panel kept them)</td></tr>';

                continue;
            }
            $lagged = $st['minutes'] > 0 && $st['lag_minutes'] / $st['minutes'] >= WarAdvice::LAGGED;
            $html .= '<td style="' . $td . '">' . (int) $st['minutes'] . '</td><td style="' . $td . '">' . (int) $st['peak_players'] . '</td>'
                . '<td style="' . $td . ';color:' . Presenter::tpsColor($st['min_tps'] === null ? null : (float) $st['min_tps']) . '">' . $n($st['min_tps']) . '</td>'
                . '<td style="' . $td . '">' . $n($st['avg_tps']) . '</td><td style="' . $td . '">' . $n($st['max_mspt']) . '</td>'
                . '<td style="' . $td . ($lagged ? ';color:' . Presenter::RED : '') . '">' . (int) $st['lag_minutes'] . '</td><td style="' . $td . '">' . e((string) ($st['worst_shard'] ?? '–')) . '</td></tr>';
        }

        return $html . '</tbody></table></div>';
    }
}
