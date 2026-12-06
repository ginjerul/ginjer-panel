<?php

namespace Ginjer\Network\Filament\Admin\Resources\Networks\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Ginjer\Network\Filament\Admin\Resources\Networks\NetworkResource;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkTrigger;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Triggers\TriggerEngine;
use Illuminate\Database\Eloquent\Builder;

/**
 * "When this happens, do that." Discord messages need the network's update permission; commands
 * need the console permission, like the console and schedules.
 *
 * @property Network $record
 */
class NetworkTriggersPage extends Page implements HasTable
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
        return $this->record->name . ': triggers';
    }

    public function getSubheading(): ?string
    {
        return 'Each trigger waits its cooldown between runs and runs at most ' . TriggerEngine::MAX_PER_HOUR . ' times an hour. Planned work (updates, restarts, backups) raises no events. '
            . 'In a message or command, {shard}, {network}, {players} and {detail} are filled in with the shard\'s and players\' names only.';
    }

    private function canCommand(): bool
    {
        return $this->userCan('console');
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    private function triggerForm(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(100)->placeholder('Tell the staff when a shard lags'),
            Select::make('event')->label('When')->options(TriggerEngine::EVENTS)->required()->live(),
            Select::make('action')->label('Do')
                ->options(fn () => ['discord' => 'Post to Discord'] + ($this->canCommand() ? ['command' => 'Run console commands'] : []))
                ->default('discord')->required()->selectablePlaceholder(false)->live(),
            Textarea::make('payload')->label(fn (Get $get) => $get('action') === 'command' ? 'Commands' : 'Message')->required()->rows(3)
                ->placeholder(fn (Get $get) => $get('action') === 'command' ? "say {shard} is struggling, hold on!" : '{shard} is lagging. {detail}')
                ->helperText(fn (Get $get) => $get('action') === 'command' ? 'One per line, without the slash (at most ' . TriggerEngine::MAX_COMMANDS . '). They run as the console.' : 'Posted to the network\'s Discord webhook (set it under Discord on the network).'),
            Select::make('targets')->label('Commands run on')
                ->options(['shard' => 'The shard it\'s about', 'shards' => 'Every shard', 'proxy' => 'The proxy', 'all' => 'Shards and proxy'])
                ->default('shard')->selectablePlaceholder(false)
                ->visible(fn (Get $get) => $get('action') === 'command'),
            TextInput::make('cooldown_minutes')->label('At most once every')->numeric()->integer()->minValue(1)->maxValue(1440)->suffix('minutes')->default(10)->required(),
            Toggle::make('enabled')->default(true),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function guard(array $data): void
    {
        if (($data['action'] ?? '') === 'command' && !$this->canCommand()) {
            throw new \RuntimeException('Commands need the console permission.');
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exclude_back')->label('Back to the network')->icon('tabler-arrow-left')->color('gray')
                ->url(fn () => NetworkResource::getUrl('edit', ['record' => $this->record])),
            Action::make('exclude_add')->label('Add a trigger')->icon('tabler-plus')
                ->schema($this->triggerForm())
                ->action(function (array $data) {
                    try {
                        $this->guard($data);
                        $trigger = NetworkTrigger::create(['network_id' => $this->record->id] + $data);
                        NetworkLog::record($this->record, 'trigger', "Trigger \"{$trigger->name}\" added", TriggerEngine::EVENTS[$trigger->event] . ' → ' . $trigger->action);
                    } catch (\Throwable $exception) {
                        Notification::make()->title('Not added')->body($exception->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => NetworkTrigger::query()->where('network_id', $this->record->id)->orderBy('name'))
            ->paginated(false)
            ->columns([
                ToggleColumn::make('enabled')->label('On')->disabled(fn (NetworkTrigger $t) => $t->action === 'command' && !$this->canCommand()),
                TextColumn::make('name')->description(fn (NetworkTrigger $t) => mb_strimwidth(str_replace("\n", ' / ', (string) $t->payload), 0, 90, '…')),
                TextColumn::make('event')->label('When')->formatStateUsing(fn ($state) => TriggerEngine::EVENTS[$state] ?? $state),
                TextColumn::make('action')->label('Do')->badge()->formatStateUsing(fn ($state) => $state === 'command' ? 'Commands' : 'Discord'),
                TextColumn::make('last_fired_at')->label('Last ran')->since()->placeholder('Not yet'),
            ])
            ->recordActions([
                Action::make('exclude_edit')->label('Edit')->icon('tabler-pencil')->color('gray')
                    ->visible(fn (NetworkTrigger $t) => $t->action !== 'command' || $this->canCommand())
                    ->fillForm(fn (NetworkTrigger $t) => $t->only(['name', 'event', 'action', 'payload', 'targets', 'cooldown_minutes', 'enabled']))
                    ->schema($this->triggerForm())
                    ->action(function (NetworkTrigger $t, array $data) {
                        try {
                            $this->guard($data);
                            $t->update($data);
                        } catch (\Throwable $exception) {
                            Notification::make()->title('Not changed')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('exclude_delete')->label('Delete')->icon('tabler-trash')->color('danger')
                    ->visible(fn (NetworkTrigger $t) => $t->action !== 'command' || $this->canCommand())
                    ->requiresConfirmation()
                    ->action(function (NetworkTrigger $t) {
                        NetworkLog::record($this->record, 'trigger', "Trigger \"{$t->name}\" deleted");
                        $t->delete();
                    }),
            ])
            ->emptyStateIcon('tabler-bolt')
            ->emptyStateHeading('No triggers yet')
            ->emptyStateDescription('For example: when a shard starts lagging, post to Discord; when a backup fails, run "say" on every shard.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
