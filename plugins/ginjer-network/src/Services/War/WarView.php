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
}
