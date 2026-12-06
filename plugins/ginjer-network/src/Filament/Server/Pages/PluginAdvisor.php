<?php

namespace Ginjer\Network\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Ginjer\Network\Jobs\RunPluginAdvisor;
use Ginjer\Network\Services\Optimizer\ServerOptimizer;
use Ginjer\Network\Services\Ops\ServerTools;
use Ginjer\Network\Services\Perf\Presenter;
use Ginjer\Network\Services\Perf\ServerMetrics;
use Ginjer\Network\Services\Plugins\PluginActions;
use Ginjer\Network\Services\Plugins\ServerAdvisor;
use Ginjer\Network\Services\Plugins\SettingEdit;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Plugin advisor: which plugins to update, switch off or change the settings of, each with the
 * evidence (a profile, a log line, the plugin's own words), and a way to change any one setting of
 * any plugin's YAML config.
 */
class PluginAdvisor extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-stethoscope';

    protected static ?string $slug = 'plugin-advisor';

    protected static ?int $navigationSort = 33;

    public static function getNavigationLabel(): string
    {
        return 'Plugin advisor';
    }

    public function getTitle(): string
    {
        return 'Plugin advisor';
    }

    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return user()?->can(SubuserPermission::FileUpdate, $server) && parent::canAccess();
    }

    private function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    /** @return array<string, mixed>|null */
    private function result(): ?array
    {
        return ServerAdvisor::latest($this->server());
    }

    private function running(): bool
    {
        return Cache::has(RunPluginAdvisor::runningKey($this->server()->id));
    }

    /** A profile is started with console commands, so it needs the console permission. */
    private function canUseConsole(): bool
    {
        return (bool) user()?->can(SubuserPermission::ControlConsole, $this->server());
    }

    /** Whether the person may also change the other shards: that's the network's admin side. */
    private function canEveryShard(): bool
    {
        $network = PluginActions::network($this->server());

        return $network !== null && (bool) user()?->can('update', $network);
    }

    public function getSubheading(): string|HtmlString|null
    {
        $result = $this->result();

        return ($this->running() ? 'Working on it… ' : '')
            . ($result ? 'Checked ' . Carbon::parse($result['generated'])->diffForHumans() . '. ' : 'Not checked yet: press "Check plugins". ')
            . 'Every suggestion shows what it rests on. Switching a plugin off renames its jar (nothing is deleted), and changes apply after a restart.';
    }

    protected function getHeaderActions(): array
    {
        $server = $this->server();

        return [
            Action::make('exclude_check')
                ->label('Check plugins')
                ->icon('tabler-search')
                ->disabled(fn () => $this->running())
                ->action(function () use ($server) {
                    RunPluginAdvisor::dispatch($server->id, user()?->id);
                    Notification::make()->title('Checking the plugins')->body('It reads every plugin and the log: a minute the first time. The result shows here.')->success()->send();
                }),
            Action::make('exclude_profile')
                ->label('Profile it')
                ->icon('tabler-flame')
                ->color('gray')
                ->visible(fn () => $this->canUseConsole())
                ->disabled(fn () => $this->running())
                ->modalHeading('Record a profile')
                ->modalDescription('spark samples what the server thread is doing and the panel works out how much of it each plugin used. Players keep playing; it costs a little CPU while it runs. Record it while the lag is happening.')
                ->fillForm(['seconds' => 120])
                ->schema([Select::make('seconds')->label('For')->options([60 => '1 minute', 120 => '2 minutes', 300 => '5 minutes'])->selectablePlaceholder(false)])
                ->modalSubmitActionLabel('Start')
                ->action(function (array $data) use ($server) {
                    if (!$this->canUseConsole()) {
                        return; // starting a profile sends console commands
                    }
                    $tools = app(ServerTools::class);
                    if ($tools->findPlugin($server, ServerTools::SPARK) === null) {
                        try {
                            $file = $tools->installFromModrinth($server, ServerTools::SPARK);
                            Notification::make()->title('Installed spark')->body("Downloaded $file. Restart the server so it loads, then profile again.")->success()->persistent()->send();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Couldn\'t install spark')->body($exception->getMessage())->danger()->send();
                        }

                        return;
                    }
                    RunPluginAdvisor::dispatch($server->id, user()?->id, (int) $data['seconds']);
                    Notification::make()->title('Profiling')->body('It takes ' . (int) $data['seconds'] . ' seconds plus the check. The server must be running.')->success()->send();
                }),
            $this->settingAction('exclude_change', 'Change a setting', false),
            Action::make('exclude_revert')
                ->label('Undo last change')
                ->icon('tabler-arrow-back-up')
                ->color('gray')
                ->visible(fn () => app(ServerOptimizer::class)->lastBackup($server, 'setting') !== null)
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Puts back this server\'s file from before the last setting change ('
                    . app(ServerOptimizer::class)->lastBackup($server, 'setting')?->created_at?->diffForHumans() . '): '
                    . implode('; ', app(ServerOptimizer::class)->lastBackup($server, 'setting')?->changes ?? [])
                    . '. Only on this server: a change made on every shard is undone on each shard separately. Restart afterwards.')
                ->action(function () use ($server) {
                    $count = app(ServerOptimizer::class)->revert($server, 'setting');
                    ServerAdvisor::forget($server);
                    Notification::make()->title("Put back $count file(s)")->success()->send();
                }),
        ];
    }

    /**
     * The "change one setting of any plugin" dialog. As a row action ($fromRow) it starts with that
     * row's plugin, file and setting filled in.
     */
    private function settingAction(string $name, string $label, bool $fromRow): Action
    {
        $server = $this->server();
        $files = function (?string $plugin) use ($server): array {
            if (!$plugin || !preg_match('/^[\w .-]+$/', $plugin)) {
                return [];
            }
            $entries = rescue(fn () => app(\App\Repositories\Daemon\DaemonFileRepository::class)->setServer($server)->getDirectory("plugins/$plugin"), [], false);

            return collect($entries)->filter(fn ($e) => ($e['file'] ?? false) && preg_match('/\.ya?ml$/i', $e['name'] ?? ''))
                ->mapWithKeys(fn ($e) => ["plugins/$plugin/{$e['name']}" => $e['name']])->all();
        };

        return Action::make($name)
            ->label($label)
            ->icon($fromRow ? 'tabler-adjustments' : 'tabler-adjustments-horizontal')
            ->color('gray')
            ->modalHeading('Change a plugin setting')
            ->modalDescription('One value in a plugin\'s .yml config. Comments and everything else stay exactly as they are; the file is backed up first (Undo last change). Lists and sections are edited in the file manager. The plugin reads it at its next start.')
            ->fillForm(function (?array $record = null) use ($fromRow) {
                $hint = $fromRow ? ($record['hint'] ?? null) : null;

                return $hint ? ['plugin' => $hint['plugin'], 'path' => $hint['path'], 'key' => $hint['key'], 'value' => $hint['value'], 'every_shard' => false] : ['every_shard' => false];
            })
            ->schema([
                Select::make('plugin')->label('Plugin')->required()->live()
                    ->options(fn () => collect($this->result()['plugins'] ?? app(ServerAdvisor::class)->inventory($server))->where('enabled', true)->pluck('name', 'name')->all())
                    ->searchable(),
                Select::make('path')->label('Config file')->required()->live()
                    ->options(fn (Get $get) => $files($get('plugin')))
                    ->helperText('Only .yml files in the plugin\'s folder.'),
                TextInput::make('key')->label('Setting')->required()->live(onBlur: true)->placeholder('some-section.some-setting')
                    ->helperText('Sections are joined with dots: general.max-homes'),
                Placeholder::make('current')->label('Now')
                    ->content(function (Get $get) use ($server) {
                        if (!$get('path') || !$get('key')) {
                            return '–';
                        }
                        try {
                            $content = (string) app(\App\Repositories\Daemon\DaemonFileRepository::class)->setServer($server)->getContent($get('path'), ServerAdvisor::MAX_CONFIG * 8);
                        } catch (FileNotFoundException) {
                            return 'No such file.';
                        } catch (Throwable $exception) {
                            return $exception->getMessage();
                        }
                        $now = SettingEdit::inspect($content, $get('key'));

                        return $now['status'] === 'ok' ? "{$now['value']}  ({$now['type']})" : $now['note'];
                    }),
                TextInput::make('value')->label('New value')->required()->helperText('true or false, a number, or text: the same kind as now.'),
                Toggle::make('every_shard')->label('On every shard of the network')
                    ->visible(fn () => $this->canEveryShard())
                    ->helperText('If Config sync keeps this file the same everywhere, it\'s changed on the sync\'s source shard and synced, so the next sync doesn\'t undo it.'),
            ])
            ->modalSubmitActionLabel('Change it')
            ->action(function (array $data) use ($server) {
                try {
                    $result = app(PluginActions::class)->setSetting($server, $data['path'], $data['key'], $data['value'], (bool) ($data['every_shard'] ?? false) && $this->canEveryShard(), user()?->id);
                    Notification::make()
                        ->title($result['changed'] === [] ? 'Nothing to change' : $data['key'] . ' changed on ' . implode(', ', $result['changed']))
                        ->body(trim(($result['note'] ?? '') . ' ' . ($result['skipped'] === [] ? '' : 'Skipped: ' . implode('; ', $result['skipped']) . '.') . ($result['changed'] === [] ? '' : ' Restart to apply.')))
                        ->color($result['skipped'] === [] ? 'success' : 'warning')
                        ->send();
                } catch (Throwable $exception) {
                    Notification::make()->title('Not changed')->body($exception->getMessage())->danger()->send();
                }
            });
    }

    /** @return array<string, array<string, mixed>> table rows: findings and the settings plugins flag, by id */
    private function rows(): array
    {
        $result = $this->result();
        if ($result === null) {
            return [];
        }
        $rows = [];
        foreach ($result['findings'] as $f) {
            $rows[$f['id']] = $f + ['row' => 'finding'];
        }
        foreach ($result['hints'] as $h) {
            $id = "hint:{$h['plugin']}:{$h['key']}";
            $already = $h['suggest'] !== null && $h['value'] === $h['suggest'];
            $rows[$id] = [
                'id' => $id, 'row' => 'hint', 'plugin' => $h['plugin'], 'level' => $h['suggest'] !== null && !$already ? 'warning' : 'info', 'kind' => 'configure',
                'title' => "{$h['plugin']}: {$h['key']} is {$h['value']}",
                'detail' => $already ? 'Already as the plugin\'s own comment suggests.' : 'The plugin\'s config says: "' . $h['comment'] . '"',
                'evidence' => ["{$h['path']}: {$h['key']}"], 'impact' => 5.0, 'action' => null, 'disable' => null, 'blocked' => null, 'hint' => $h + ['already' => $already],
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        $server = $this->server();
        $colors = ['danger' => 'danger', 'warning' => 'warning', 'info' => 'gray'];

        return $table
            ->records(fn () => $this->rows())
            ->paginated(false)
            ->poll(fn () => $this->running() ? '5s' : null)
            ->columns([
                TextColumn::make('level')->label('')->badge()
                    ->formatStateUsing(fn (string $state, array $record) => $record['row'] === 'hint' ? 'Setting' : ['danger' => 'Needs attention', 'warning' => 'Worth doing', 'info' => 'FYI'][$state])
                    ->color(fn (string $state) => $colors[$state] ?? 'gray')
                    ->width('1%'),
                TextColumn::make('title')->label('What')->wrap()
                    ->description(fn (array $record) => new HtmlString('<span style="white-space:normal">' . e($record['detail']) . '</span>'))
                    ->tooltip(fn (array $record) => $record['evidence'] === [] ? null : 'Evidence: ' . implode(' · ', $record['evidence'])),
            ])
            ->recordActions([
                Action::make('exclude_disable')
                    ->label('Switch off')
                    ->icon('tabler-plug-off')
                    ->color('danger')
                    ->visible(fn (array $record) => ($record['disable']['file'] ?? null) !== null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => "Switch off {$record['plugin']}?")
                    ->modalDescription(fn (array $record) => "Renames {$record['disable']['file']} to .disabled: nothing is deleted, and switching it back on is one click on the Plugins page. It stops loading at the next restart.")
                    ->schema([Toggle::make('every_shard')->label('On every shard of the network')->visible(fn () => $this->canEveryShard())])
                    ->action(function (array $record, array $data) use ($server) {
                        try {
                            $result = app(PluginActions::class)->switch($server, $record['disable']['file'], false, (bool) ($data['every_shard'] ?? false) && $this->canEveryShard());
                            Notification::make()->title("{$record['plugin']} switched off on {$result['changed']} server(s)")->body($result['failed'] === [] ? 'Restart to apply it.' : 'Failed: ' . implode('; ', $result['failed']))->color($result['failed'] === [] ? 'success' : 'warning')->send();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Not switched off')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('exclude_enable')
                    ->label('Switch on')
                    ->icon('tabler-plug')
                    ->visible(fn (array $record) => ($record['action']['type'] ?? null) === 'enable')
                    ->action(function (array $record) use ($server) {
                        try {
                            app(PluginActions::class)->switch($server, $record['action']['file'], true);
                            Notification::make()->title("{$record['action']['plugin']} switched on")->body('Restart to apply it.')->success()->send();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Not switched on')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('exclude_apply_hint')
                    ->label(fn (array $record) => 'Set to ' . $record['hint']['suggest'])
                    ->icon('tabler-check')
                    ->visible(fn (array $record) => $record['row'] === 'hint' && $record['hint']['suggest'] !== null && !$record['hint']['already'])
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => "Changes {$record['hint']['key']} in {$record['hint']['path']} from {$record['hint']['value']} to {$record['hint']['suggest']}, as the plugin's own comment advises. The file is backed up first. Restart to apply it.")
                    ->schema([Toggle::make('every_shard')->label('On every shard of the network')->visible(fn () => $this->canEveryShard())])
                    ->action(function (array $record, array $data) use ($server) {
                        $h = $record['hint'];
                        try {
                            $result = app(PluginActions::class)->setSetting($server, $h['path'], $h['key'], $h['suggest'], (bool) ($data['every_shard'] ?? false) && $this->canEveryShard(), user()?->id);
                            Notification::make()->title($h['key'] . ' changed on ' . (implode(', ', $result['changed']) ?: 'nothing'))->body(trim(($result['note'] ?? '') . ' Restart to apply it.'))->success()->send();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Not changed')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                $this->settingAction('exclude_change_row', 'Change…', true)
                    ->visible(fn (array $record) => $record['row'] === 'hint' && $record['hint']['suggest'] === null),
            ])
            ->emptyStateIcon('tabler-stethoscope')
            ->emptyStateHeading(fn () => $this->result() === null ? 'Not checked yet' : 'Nothing to suggest')
            ->emptyStateDescription(fn () => $this->result() === null ? 'Check plugins reads every plugin, the log and the plugins\' own config comments.' : 'No errors, conflicts or flagged settings found. A profile (Profile it) shows where tick time goes.');
    }

    public function content(Schema $schema): Schema
    {
        $server = $this->server();
        $result = $this->result();

        $live = '';
        try {
            $window = app(ServerMetrics::class)->window($server);
            $live = Presenter::chips($window);
        } catch (Throwable) {
            // Wings not answering: the table below still works from the last check
        }

        $sections = [Section::make('Right now')->collapsible()->schema([Html::make(new HtmlString($live ?: '<p>No live numbers: the server isn\'t running or isn\'t a Reef server.</p>'))])];

        $profile = $result['profile'] ?? null;
        if ($profile !== null) {
            $rows = '';
            foreach (array_slice($profile['plugins'], 0, 12, true) as $name => $p) {
                $pct = round($p['share'] * 100, 1);
                $rows .= '<tr><td style="padding:5px 8px;font-weight:600">' . e($name) . '</td>'
                    . '<td style="padding:5px 8px;width:40%"><div style="height:8px;border-radius:4px;background:rgba(127,127,127,.2)"><div style="height:8px;border-radius:4px;width:' . min(100, $pct * 2) . '%;background:' . ($pct >= 25 ? Presenter::RED : ($pct >= 10 ? Presenter::AMBER : '#60a5fa')) . '"></div></div></td>'
                    . '<td style="padding:5px 8px;text-align:right">' . $pct . '%</td>'
                    . '<td style="padding:5px 8px;text-align:right;opacity:.8">' . ($p['per_tick'] !== null ? number_format($p['per_tick'], 2) . ' ms/tick' : '') . '</td>'
                    . '<td style="padding:5px 8px;opacity:.7;font-size:12px">' . e($p['hot'][0]['method'] ?? '') . '</td></tr>';
            }
            $sections[] = Section::make('Where the tick time went')
                ->description('Profile of the ' . $profile['thread'] . ', ' . $profile['seconds'] . ' seconds, recorded ' . Carbon::parse($profile['recorded'] ?? now())->diffForHumans() . '. A plugin is charged for its own code and for what it waits on (a database call), not for the server calling it. Everything else is the game itself: ' . number_format(100 * (1 - array_sum(array_column($profile['plugins'], 'share'))), 1) . '%.')
                ->collapsible()
                ->schema([Html::make(new HtmlString($rows === '' ? '<p>No plugin showed up in this profile.</p>' : '<table style="width:100%">' . $rows . '</table>'))]);
        }

        $sections[] = EmbeddedTable::make();

        return $schema->components($sections);
    }
}
