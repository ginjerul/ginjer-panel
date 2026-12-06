<?php

namespace Ginjer\Network\Filament\Admin\Resources\Networks\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Ginjer\Network\Filament\Admin\Resources\Networks\NetworkResource;
use Ginjer\Network\Jobs\ChangeWarMode;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\War\WarAdvice;
use Ginjer\Network\Services\War\WarHistory;
use Ginjer\Network\Services\War\WarMode;
use Ginjer\Network\Services\War\WarSettings;
use Ginjer\Network\Services\War\WarView;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * War mode: what keeps a server smooth while many players fight, switched on and off for every
 * shard together; a checklist before the war and the shards' numbers during it.
 *
 * @property Network $record
 */
class NetworkWarPage extends Page
{
    use Concerns\ChecksNetworkAccess;
    use InteractsWithRecord;

    protected static string $resource = NetworkResource::class;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->checkNetworkAccess();
    }

    public function getTitle(): string
    {
        return $this->record->name . ': war mode';
    }

    public function getSubheading(): ?string
    {
        $r = $this->record;
        if ($r->war_mode) {
            return 'War mode is ON' . ($r->war_started_at ? ' since ' . $r->war_started_at->diffForHumans() : '') . ($r->war_end_at ? ', planned to end ' . $r->war_end_at->diffForHumans() : '') . '.';
        }

        return 'Off' . ($r->war_start_at ? '; planned to start ' . $r->war_start_at->diffForHumans() : '') . '. Turning it on makes every shard cope better with a big fight, and turning it off puts every setting back as it was.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exclude_back')->label('Back to the network')->icon('tabler-arrow-left')->color('gray')
                ->url(fn () => NetworkResource::getUrl('edit', ['record' => $this->record])),
            Action::make('exclude_start')
                ->label('Start war mode')
                ->icon('tabler-swords')
                ->color('danger')
                ->visible(fn () => !$this->record->war_mode && $this->userCan('control'))
                ->requiresConfirmation()
                ->modalHeading('Start war mode?')
                ->modalDescription('A network backup is taken first (if "Back up first" is on), then every shard\'s Reef settings change as shown under Settings, and dropped items, arrows and xp orbs are cleared once. Nothing restarts. The old values are saved and come back when you end war mode.')
                ->modalSubmitActionLabel('Start')
                ->action(function () {
                    ChangeWarMode::dispatch($this->record->id, true, (int) auth()->id());
                    Notification::make()->title('Starting war mode')->body('The result goes to your notifications.')->warning()->send();
                }),
            Action::make('exclude_end')
                ->label('End war mode')
                ->icon('tabler-flag-off')
                ->color('success')
                ->visible(fn () => $this->record->war_mode && $this->userCan('control'))
                ->requiresConfirmation()
                ->modalDescription('Puts every setting back as it was before war mode, on every shard.')
                ->action(function () {
                    ChangeWarMode::dispatch($this->record->id, false, (int) auth()->id());
                    Notification::make()->title('Ending war mode')->body('The result goes to your notifications.')->success()->send();
                }),
            Action::make('exclude_plan')
                ->label('Plan a war')
                ->icon('tabler-calendar-event')
                ->color('gray')
                ->visible(fn () => $this->userCan('control'))
                ->modalDescription('War mode starts and ends by itself at these times (the panel\'s time zone). Leave one empty to skip it.')
                ->fillForm(fn () => ['start' => $this->record->war_start_at, 'end' => $this->record->war_end_at])
                ->schema([
                    DateTimePicker::make('start')->label('Start')->seconds(false)->minDate(now()->startOfMinute())->helperText('A little before the war, so the backup and the clear are done.'),
                    DateTimePicker::make('end')->label('End')->seconds(false),
                ])
                ->action(function (array $data) {
                    $start = filled($data['start'] ?? null) ? \Illuminate\Support\Carbon::parse($data['start']) : null;
                    $end = filled($data['end'] ?? null) ? \Illuminate\Support\Carbon::parse($data['end']) : null;
                    if ($start && $end && $end->lte($start)) {
                        Notification::make()->title('The end must be after the start')->danger()->send();

                        return;
                    }
                    $this->record->update(['war_start_at' => $start, 'war_end_at' => $end]);
                    NetworkLog::record($this->record, 'war', 'War planned', ($start ? 'Start ' . $start->toDateTimeString() : 'No start') . ($end ? ', end ' . $end->toDateTimeString() : ''));
                    Notification::make()->title('Saved')->success()->send();
                }),
            Action::make('exclude_settings')
                ->label('Settings')
                ->icon('tabler-adjustments')
                ->color('gray')
                ->visible(fn () => $this->userCan('update'))
                ->modalWidth('3xl')
                ->modalDescription('What war mode changes. Reef\'s settings live in reef.yml, Nodes\' in plugins/nodes/config.yml; the old values are saved and put back when war mode ends. Changes here apply the next time war mode starts.')
                ->fillForm(function () {
                    $s = WarMode::settings($this->record);
                    $s['nodes_explode_chests'] = $s['nodes_explode_chests'] === null ? null : (int) $s['nodes_explode_chests'];

                    return $s;
                })
                ->schema([
                    Section::make('Reef: less to simulate')->columns(3)->schema([
                        TextInput::make('min_view')->label('Lowest view distance')->numeric()->minValue(2)->maxValue(32)->helperText('Chunks.'),
                        TextInput::make('min_simulation')->label('Lowest simulation distance')->numeric()->minValue(2)->maxValue(32),
                        TextInput::make('lower_above_mspt')->label('Lower the distances above (ms)')->numeric()->helperText('Reef\'s own is 45.'),
                        TextInput::make('raise_below_mspt')->label('Raise them again below (ms)')->numeric()->helperText('Must be lower than the one above.'),
                        TextInput::make('raise_after_seconds')->label('…once it stays there for (s)')->numeric(),
                    ]),
                    Section::make('Reef: ground clutter')->columns(3)->schema([
                        Toggle::make('clear_on_start')->label('Clear items, arrows and xp when war mode starts')->columnSpanFull(),
                        TextInput::make('clear_every_minutes')->label('Clear every (minutes)')->numeric(),
                        TextInput::make('clear_warn_seconds')->label('Warn players (seconds before)')->numeric(),
                        TextInput::make('chunk_items')->label('Items kept per chunk')->numeric(),
                        TextInput::make('chunk_arrows')->label('Arrows kept per chunk')->numeric(),
                        TextInput::make('chunk_xp')->label('XP orbs kept per chunk')->numeric(),
                    ]),
                    Section::make('Nodes (leave empty to change nothing)')->columns(3)->schema([
                        TextInput::make('nodes_max_attacks')->label('Attacks at once (maxConcurrentAttacks)')->numeric()->minValue(0)->helperText('0 is no limit. Each running attack is ticked every second.'),
                        TextInput::make('nodes_max_attacks_per_town')->label('Attacks per town (maxAttacksPerTown)')->numeric()->minValue(0),
                        Select::make('nodes_explode_chests')->label('Chests in explosions (explodeChests)')
                            ->options([1 => 'Burst into items', 0 => 'Survive blasts'])->placeholder('Leave as it is')
                            ->helperText('Surviving saves the pile of items a burst chest makes.'),
                    ]),
                ])
                ->action(function (array $data) {
                    $data['nodes_explode_chests'] = ($data['nodes_explode_chests'] ?? null) === null || $data['nodes_explode_chests'] === '' ? null : (bool) (int) $data['nodes_explode_chests'];
                    $this->record->update(['war_settings' => WarSettings::normalize($data)]);
                    NetworkLog::record($this->record, 'war', 'War mode settings changed');
                    Notification::make()->title('Saved')->body($this->record->war_mode ? 'War mode is on: end it and start it again to use them.' : 'They apply the next time war mode starts.')->success()->send();
                }),
        ];
    }

    /** @return list<array{started_at: string, ended_at: ?string, stats: ?array<string, mixed>, settings: ?array<string, mixed>}> */
    private function wars(): array
    {
        return array_map(fn ($w) => ['started_at' => $w->started_at->toIso8601String(), 'ended_at' => $w->ended_at?->toIso8601String(), 'stats' => $w->stats, 'settings' => $w->settings], WarHistory::recent($this->record));
    }

    /** Takes the settings of one suggestion. The values come from the panel's own advice, not from the page. */
    public function applySuggestion(string $id): void
    {
        abort_unless($this->userCan('update'), 403);
        $suggestion = collect(WarAdvice::suggest(WarMode::settings($this->record), $this->wars()))->firstWhere('id', $id);
        if ($suggestion === null || $suggestion['changes'] === []) {
            Notification::make()->title('That suggestion has changed: look at the page again')->warning()->send();

            return;
        }
        $this->record->update(['war_settings' => WarSettings::normalize([...WarMode::settings($this->record), ...$suggestion['changes']])]);
        NetworkLog::record($this->record, 'war', 'War mode settings changed from a suggestion', $suggestion['title']);
        Notification::make()->title('Saved')->body($this->record->war_mode ? 'War mode is on: end it and start it again to use them.' : 'They apply the next time war mode starts.')->success()->send();
    }

    public function content(Schema $schema): Schema
    {
        $war = app(WarMode::class);
        try {
            $checklist = WarView::checklist($war->checklist($this->record));
            $live = WarView::live($war->live($this->record));
        } catch (Throwable $exception) {
            $checklist = $live = '<p style="color:#ef4444">Couldn\'t read the network: ' . e($exception->getMessage()) . '</p>';
        }
        $settings = WarMode::settings($this->record);
        $summary = '<ul style="margin:0;padding-left:20px;list-style:disc">'
            . '<li>Reef lowers the view distance down to ' . (int) $settings['min_view'] . ' and the simulation distance down to ' . (int) $settings['min_simulation'] . ' when a tick takes over ' . $settings['lower_above_mspt'] . ' ms, and raises them again below ' . $settings['raise_below_mspt'] . ' ms for ' . (int) $settings['raise_after_seconds'] . ' s.</li>'
            . '<li>Dropped items, arrows and xp orbs are cleared every ' . (int) $settings['clear_every_minutes'] . ' minutes' . ($settings['clear_on_start'] ? ' and once when it starts' : '') . ', and a chunk keeps at most ' . (int) $settings['chunk_items'] . ' items, ' . (int) $settings['chunk_arrows'] . ' arrows and ' . (int) $settings['chunk_xp'] . ' orbs. Mobs are never touched.</li>'
            . ($settings['nodes_max_attacks'] !== null ? '<li>At most ' . ($settings['nodes_max_attacks'] ?: 'any number of') . ' attacks at once.</li>' : '')
            . ($settings['nodes_explode_chests'] !== null ? '<li>Chests ' . ($settings['nodes_explode_chests'] ? 'burst into items' : 'survive explosions') . '.</li>' : '')
            . '</ul>';

        return $schema->components([
            Section::make('Before the war')->description('Things worth fixing first.')->schema([Html::make(new HtmlString($checklist))]),
            Section::make('Right now')->description('Reload the page to refresh. Entities, chunks and the distances in force come from Reef\'s own file.')->schema([Html::make(new HtmlString($live))]),
            Section::make('Next war')->description('From how the last wars went with war mode on.')->schema([Html::make(new HtmlString(
                WarView::advice(WarAdvice::suggest($settings, $this->wars()), $this->userCan('update'), ['rebalance' => NetworkResource::getUrl('rebalance', ['record' => $this->record])])
            ))]),
            Section::make('Past wars')->schema([Html::make(new HtmlString(WarView::history($this->wars())))]),
            Section::make('What war mode does')->schema([Html::make(new HtmlString($summary))]),
        ]);
    }
}
