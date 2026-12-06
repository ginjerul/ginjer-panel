<?php

namespace Ginjer\Network\Services\Perf;

use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Filament\Admin\Resources\Networks\NetworkResource;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\ShardMetric;
use Illuminate\Support\HtmlString;

/** The "Right now" card on a network: every shard's numbers and what to do about them. Database only, no Wings. */
final class NetworkSummary
{
    /** @return array<string, array<string, mixed>> shard => Diagnosis::window() */
    public static function windows(Network $network): array
    {
        $rows = ShardMetric::where('network_id', $network->id)->where('recorded_at', '>=', now()->subMinutes(ServerMetrics::MINUTES))
            ->orderBy('recorded_at')->get()->groupBy('shard');
        $out = [];
        foreach ($network->loadMissing('members')->membersWithRole(MemberRole::Shard)->sortBy('shard_name') as $member) {
            $minutes = ($rows[$member->shard_name] ?? collect())->map(fn (ShardMetric $m) => ['tps' => $m->tps, 'mspt' => $m->mspt, 'players' => $m->players])->all();
            $out[(string) $member->shard_name] = Diagnosis::window($minutes, null);
        }

        return $out;
    }

    public static function html(Network $network): HtmlString
    {
        $windows = self::windows($network);
        if ($windows === []) {
            return new HtmlString('<p>No shards yet.</p>');
        }
        $rebalance = ['rebalance' => ['Open Rebalance shards', NetworkResource::getUrl('rebalance', ['record' => $network], panel: 'admin')]];
        $servers = $network->membersWithRole(MemberRole::Shard)->mapWithKeys(fn ($m) => [(string) $m->shard_name => $m->server]);
        $html = '';
        foreach ($windows as $shard => $w) {
            $suggestions = Diagnosis::suggest($w);
            $server = $servers[$shard] ?? null;
            // the shard's own pages are in the server panel
            $links = $server === null ? [] : [
                'profile' => ['Profile this shard (Plugin advisor)', \Ginjer\Network\Filament\Server\Pages\PluginAdvisor::getUrl(panel: 'server', tenant: $server)],
                'optimizer' => ['Open this shard\'s Performance page', \Ginjer\Network\Filament\Server\Pages\Performance::getUrl(panel: 'server', tenant: $server)],
                'hotspots' => ['Open lag hotspots', \Ginjer\Network\Filament\Server\Pages\Hotspots::getUrl(panel: 'server', tenant: $server)],
            ];
            $html .= '<div style="margin-bottom:18px"><div style="font-weight:600;margin-bottom:6px">' . e($shard) . '</div>' . Presenter::chips($w)
                . (($suggestions[0]['id'] ?? '') === 'collecting' ? '' : Presenter::suggestions($suggestions, $links)) . '</div>';
        }
        $imbalance = Diagnosis::imbalance($windows);
        if ($imbalance !== []) {
            $html = '<div style="margin-bottom:18px">' . Presenter::suggestions($imbalance, $rebalance) . '</div>' . $html;
        }

        return new HtmlString($html);
    }
}
