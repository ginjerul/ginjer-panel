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
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Ops\NetworkInstaller;
use Ginjer\Network\Services\Ops\ServerTools;
use Throwable;

/**
 * Search Modrinth and put a plugin on every shard (and the proxy) of the network.
 *
 * @property Network $record
 */
class NetworkInstallPage extends Page implements HasTable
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
        return $this->record->name . ': install a plugin';
    }

    public function getSubheading(): ?string
    {
        return 'Search Modrinth. Each server downloads the build made for its own Minecraft version (a plugin without one is refused, not installed broken), and a server that already has it is skipped. Plugins load at the next restart.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exclude_back')
                ->label('Back to the network')
                ->icon('tabler-arrow-left')
                ->color('gray')
                ->url(fn () => NetworkResource::getUrl('edit', ['record' => $this->record])),
        ];
    }

    private function minecraft(): ?string
    {
        $leader = $this->record->leader()?->server;

        return $leader ? rescue(fn () => app(ServerTools::class)->minecraftVersion($leader), null, false) : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search) {
                if (blank($search)) {
                    return [];
                }
                try {
                    return collect(app(NetworkInstaller::class)->search($search, $this->minecraft()))->keyBy('slug')->all();
                } catch (Throwable $exception) {
                    Notification::make()->title('Modrinth didn\'t answer')->body($exception->getMessage())->warning()->send();

                    return [];
                }
            })
            ->searchable()
            ->paginated(false)
            ->columns([
                TextColumn::make('title')->label('Plugin')->description(fn (array $record) => $record['description'])->wrap(),
                TextColumn::make('author')->label('By'),
                TextColumn::make('downloads')->label('Downloads')->formatStateUsing(fn ($state) => number_format((int) $state)),
            ])
            ->recordActions([
                Action::make('exclude_install')
                    ->label('Install on every shard')
                    ->icon('tabler-download')
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => "Downloads {$record['title']} on each shard (the build for its Minecraft version), skipping servers that already have it. It loads at the next restart.")
                    ->schema([
                        Toggle::make('proxy')->label('Also on the proxy (its Velocity build)')->visible(fn (array $record) => $record['velocity'])
                            ->helperText('Only for plugins that have a Velocity version.'),
                    ])
                    ->action(function (array $record, array $data) {
                        try {
                            $result = app(NetworkInstaller::class)->install($this->record, $record['slug'], $record['title'], (bool) ($data['proxy'] ?? false));
                            NetworkLog::record($this->record, 'plugins', "Installed {$record['title']} on " . count($result['installed']) . ' server(s)',
                                implode("\n", array_merge($result['installed'], $result['skipped'], $result['failed'])), $result['failed'] === [] ? 'info' : 'warning');
                            Notification::make()
                                ->title("{$record['title']}: " . count($result['installed']) . ' installed, ' . count($result['skipped']) . ' skipped' . ($result['failed'] === [] ? '' : ', ' . count($result['failed']) . ' failed'))
                                ->body(implode('; ', array_merge($result['failed'], $result['skipped'])) ?: 'Restart the shards to load it.')
                                ->color($result['failed'] === [] ? 'success' : 'warning')
                                ->persistent($result['failed'] !== [])
                                ->send();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Not installed')->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->emptyStateIcon('tabler-search')
            ->emptyStateHeading('Search for a plugin')
            ->emptyStateDescription('Type a name above, for example "LuckPerms" or "Plan".');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
