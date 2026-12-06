<?php

namespace Ginjer\Network\Filament\Admin\Resources\Networks\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Ginjer\Network\Filament\Admin\Resources\Networks\NetworkResource;
use Ginjer\Network\Jobs\RefreshWorldCopies;
use Ginjer\Network\Jobs\ResetWorldFolder;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Ops\ServerLifecycle;
use Ginjer\Network\Services\Ops\WorldTools;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The network's world folders: refresh the shards' copies of each other's land, reset a dimension
 * (the Nether, the End, an extra world) and look after the old copies a reset leaves.
 *
 * @property Network $record
 */
class NetworkWorldPage extends Page implements HasTable
{
    use Concerns\ChecksNetworkAccess;
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = NetworkResource::class;

    protected function networkAbility(): string
    {
        return 'update';
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->checkNetworkAccess();
    }

    public function getTitle(): string
    {
        return $this->record->name . ': worlds';
    }

    private function busy(): ?string
    {
        return Cache::get(ResetWorldFolder::runningKey($this->record->id));
    }

    public function getSubheading(): ?string
    {
        return ($this->busy() ? $this->busy() . '… ' : '')
            . 'Only the main world (' . ($this->record->world ?: 'world') . ') is sharded: each shard is up to date for its own area. The Nether, the End and other worlds live on the leader.'
            . ($this->record->world_refreshed_at ? ' The shards\' copies of each other\'s land were last refreshed ' . $this->record->world_refreshed_at->diffForHumans() . '.' : ' The shards\' copies of each other\'s land have never been refreshed.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exclude_back')->label('Back to the network')->icon('tabler-arrow-left')->color('gray')
                ->url(fn () => NetworkResource::getUrl('edit', ['record' => $this->record])),
            Action::make('exclude_refresh')
                ->label('Refresh the shards\' copies')
                ->icon('tabler-refresh')
                ->color('warning')
                ->disabled(fn () => $this->busy() !== null)
                ->modalHeading('Refresh the world copies?')
                ->modalDescription('Across a border a shard shows terrain as it was when its copy was made. This copies every chunk from the shard that owns it into the shards that don\'t, so the other side of a border is current. A shard never gets a chunk it owns, so nothing it saved is replaced; replaced files are kept as .ginjer-old. '
                    . 'The whole network goes down while it runs (a few minutes; longer the first time, then only files changed since). A network backup is taken first.')
                ->schema([Toggle::make('everything')->label('Everything, not only what changed since the last refresh')])
                ->modalSubmitActionLabel('Refresh now')
                ->action(function (array $data) {
                    RefreshWorldCopies::dispatch($this->record->id, (int) auth()->id(), (bool) ($data['everything'] ?? false));
                    NetworkLog::record($this->record, 'world', 'World copy refresh started', null, 'warning');
                    Notification::make()->title('Refreshing')->body('The network goes down while it runs. The result goes to your notifications.')->warning()->send();
                }),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $found = app(WorldTools::class)->folders($this->record);
        $rows = [];
        foreach ($found['worlds'] as $folder => $shards) {
            $main = $folder === ($this->record->world ?: 'world');
            $rows["world:$folder"] = ['kind' => 'world', 'folder' => $folder, 'shards' => $shards, 'main' => $main];
        }
        foreach ($found['old'] as $folder => $shards) {
            $rows["old:$folder"] = ['kind' => 'old', 'folder' => $folder, 'shards' => $shards, 'main' => false];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn () => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('folder')->label('Folder')
                    ->description(fn (array $record) => $record['kind'] === 'old' ? 'An old copy from a reset' : ($record['main'] ? 'The sharded world: not reset or replaced from here' : null)),
                TextColumn::make('shards')->label('On')->badge()->formatStateUsing(fn ($state) => is_array($state) ? implode(', ', $state) : $state),
            ])
            ->recordActions([
                Action::make('exclude_reset')
                    ->label('Reset')
                    ->icon('tabler-flame')
                    ->color('danger')
                    ->visible(fn (array $record) => $record['kind'] === 'world' && !$record['main'])
                    ->disabled(fn () => $this->busy() !== null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => "Reset {$record['folder']}?")
                    ->modalDescription(fn (array $record) => "A network backup is taken, then {$record['folder']} is stopped on " . implode(', ', $record['shards'])
                        . ", the folder is renamed to {$record['folder']}" . WorldTools::OLD . 'time (kept, not deleted) and the server starts again with a freshly generated one. Anything built there is gone from the world (it stays in the old folder). Players saved inside it come back at the same coordinates in the new one.')
                    ->modalSubmitActionLabel('Reset it')
                    ->action(function (array $record) {
                        ResetWorldFolder::dispatch($this->record->id, $record['folder'], $record['shards'], (int) auth()->id());
                        Notification::make()->title("Resetting {$record['folder']}")->body('The result goes to your notifications.')->warning()->send();
                    }),
                Action::make('exclude_putback')
                    ->label('Put back')
                    ->icon('tabler-arrow-back-up')
                    ->color('gray')
                    ->visible(fn (array $record) => $record['kind'] === 'old')
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => 'Renames the old copy back to ' . preg_replace('/' . preg_quote(WorldTools::OLD, '/') . '.*$/', '', $record['folder']) . ' on ' . implode(', ', $record['shards']) . '. The server must be stopped and must not have a folder of that name (reset it or delete it first).')
                    ->action(function (array $record) {
                        $tools = app(WorldTools::class);
                        $original = preg_replace('/' . preg_quote(WorldTools::OLD, '/') . '.*$/', '', $record['folder']);
                        $done = [];
                        $problems = [];
                        foreach ($record['shards'] as $label) {
                            $server = WorldTools::shard($this->record, $label);
                            if ($server === null) {
                                continue;
                            }
                            if (app(ServerLifecycle::class)->state($server) === 'running') {
                                $problems[] = "$label is running: stop it first";
                            } elseif ($tools->exists($server, $original)) {
                                $problems[] = "$label already has $original";
                            } else {
                                $tools->rename($server, $record['folder'], $original);
                                $done[] = $label;
                            }
                        }
                        NetworkLog::record($this->record, 'world', "Put back $original", implode(', ', $done), 'warning');
                        Notification::make()->title($done === [] ? 'Nothing put back' : "$original is back on " . implode(', ', $done))->body(implode('; ', $problems) ?: null)->color($problems === [] ? 'success' : 'warning')->send();
                    }),
                Action::make('exclude_delete_old')
                    ->label('Delete')
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->visible(fn (array $record) => $record['kind'] === 'old')
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => "Deletes {$record['folder']} on " . implode(', ', $record['shards']) . ' for good. It frees the disk space; the reset can\'t be undone afterwards.')
                    ->action(function (array $record) {
                        $tools = app(WorldTools::class);
                        foreach ($record['shards'] as $label) {
                            try {
                                if ($server = WorldTools::shard($this->record, $label)) {
                                    $tools->delete($server, $record['folder']);
                                }
                            } catch (Throwable $exception) {
                                Notification::make()->title("Couldn't delete it on $label")->body($exception->getMessage())->danger()->send();
                            }
                        }
                        NetworkLog::record($this->record, 'world', "Deleted {$record['folder']}", null, 'warning');
                        Notification::make()->title('Deleted')->success()->send();
                    }),
            ])
            ->emptyStateIcon('tabler-world')
            ->emptyStateHeading('No world folders found');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
