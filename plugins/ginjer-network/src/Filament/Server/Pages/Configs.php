<?php

namespace Ginjer\Network\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Ginjer\Network\Services\ConfigFiles;
use Ginjer\Network\Services\ConfigForm;
use Ginjer\Network\Services\ConfigSchemas;
use Ginjer\Network\Services\TomlDoc;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Edits the xc and xv config files (swords, armor, guns, vehicles, ...) as a form. The options and
 * their descriptions come from the schemas bundled with the plugin. Saving changes only the keys
 * you changed: comments, other keys and their order stay as they are. Then reload xc or xv.
 */
class Configs extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-adjustments';

    protected static ?string $slug = 'xc-xv-configs';

    protected static ?int $navigationSort = 33;

    /** The file being edited, as a path under the server folder. */
    public ?string $file = null;

    /** The file's text as it was opened. Only the keys changed since then are written. */
    #[Locked]
    public string $loaded = '';

    /** @var array<string, array<string, string>> group => [path => file name] */
    #[Locked]
    public array $options = [];

    /** @var array<string, mixed> form values, by field name f0, f1, ... */
    public ?array $data = [];

    public ?string $error = null;

    /** Whether the open file has a copy from before its latest save to go back to. */
    #[Locked]
    public bool $hasBackup = false;

    /** Files saved since the last reload. */
    public int $unreloaded = 0;

    public static function getNavigationLabel(): string
    {
        return 'xc / xv configs';
    }

    public function getTitle(): string
    {
        return 'xc / xv configs';
    }

    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return user()?->can(SubuserPermission::FileUpdate, $server) && parent::canAccess();
    }

    public function mount(): void
    {
        $this->refreshList();
    }

    private function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    public function refreshList(): void
    {
        try {
            $this->options = app(ConfigFiles::class)->list($this->server());
            $this->error = null;
        } catch (Throwable $exception) {
            $this->options = [];
            $this->error = 'Couldn\'t read the server\'s files: ' . $exception->getMessage();
        }
    }

    /** Livewire: the file picker changed. */
    public function updatedFile(): void
    {
        $this->open($this->file);
    }

    public function open(?string $path): void
    {
        $this->data = [];
        $this->loaded = '';
        $this->error = null;
        $this->hasBackup = false;
        if ($path === null || $path === '') {
            $this->file = null;

            return;
        }
        try {
            $this->file = $path;
            $this->loaded = app(ConfigFiles::class)->read($this->server(), $path);
        } catch (Throwable $exception) {
            $this->loaded = '';
            $this->error = 'Couldn\'t open ' . $path . ': ' . $exception->getMessage();

            return;
        }
        $this->hasBackup = app(ConfigFiles::class)->readBackup($this->server(), $path) !== null;
        $this->form->fill($this->formState());
    }

    /** The rows of the open file, from the text it had when it was opened. */
    private function rows(): array
    {
        if ($this->file === null || $this->loaded === '' && $this->error !== null) {
            return [];
        }
        $schemas = app(ConfigSchemas::class);

        return $schemas->rows($schemas->forPath($this->file)['data'] ?? null, new TomlDoc($this->loaded));
    }

    /** @return array<string, mixed> */
    private function formState(): array
    {
        $state = [];
        foreach ($this->rows() as $i => $row) {
            $state['f' . $i] = ConfigForm::toForm($row);
        }

        return $state;
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach ($this->rows() as $i => $row) {
            $sections[$row['section']][] = $this->field($i, $row);
        }
        $components = [];
        foreach ($sections as $name => $fields) {
            $components[] = Section::make($name === '' ? 'General' : $name)
                ->description(null)
                ->columns(['default' => 1, 'lg' => 2])
                ->collapsible()
                ->schema($fields);
        }

        return $schema->statePath('data')->components($components);
    }

    private function field(int $i, array $row): mixed
    {
        $name = 'f' . $i;
        $example = $row['examples'] !== [] ? 'e.g. ' . implode(', ', array_map(fn ($e) => is_bool($e) ? ($e ? 'true' : 'false') : (string) $e, array_slice($row['examples'], 0, 3))) : null;
        $help = trim($row['description']);
        $field = match ($row['kind']) {
            'bool' => Select::make($name)->options(ConfigForm::BOOL_OPTIONS)->native(true)->selectablePlaceholder(false),
            'list:string' => Textarea::make($name)->rows(3)->autosize(),
            'list:number' => TextInput::make($name),
            'number' => TextInput::make($name)->inputMode('decimal'),
            default => TextInput::make($name),
        };
        $field = $field->label($row['key'])->helperText($help !== '' ? $help : null);
        if (!$row['present'] && $row['kind'] !== 'bool') {
            $field = $field->placeholder($example ?? 'default');
        }
        if ($row['kind'] === 'list:string') {
            $field = $field->hint('one per line');
        } elseif ($row['kind'] === 'list:number') {
            $field = $field->hint('separated by commas');
        }

        return $field->extraAttributes(['data-path' => $row['path']]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('file')
                ->label('Config file')
                ->options(fn () => $this->options)
                ->searchable()
                ->live()
                ->placeholder('Pick a file')
                ->helperText(fn () => $this->options === [] ? 'No xc or xv config files found in plugins/xc and plugins/xv.' : null),
            Text::make(fn () => $this->error ? new HtmlString('<span style="color: rgb(220 38 38)">' . e($this->error) . '</span>') : '')
                ->visible(fn () => $this->error !== null),
            Text::make(fn () => $this->hint())->visible(fn () => $this->file !== null && $this->error === null),
            EmbeddedSchema::make('form')->visible(fn () => $this->file !== null && $this->error === null),
        ]);
    }

    private function hint(): HtmlString
    {
        $schema = app(ConfigSchemas::class)->forPath((string) $this->file);
        $text = $schema === null
            ? 'No schema for this file, so only the options it already has are shown.'
            : 'Options set in the file come first. Leave an option empty to use the plugin\'s default; clear one to remove it from the file. Saving only changes what you changed.';
        if (preg_match('/^\s*extends\s*=/m', $this->loaded)) {
            $text .= ' This file has extends: an empty option takes the preset\'s value, not the plugin\'s default.';
        }
        if (str_contains($this->loaded, '[[')) {
            $text .= ' Table lists like [[element]] are not shown here, edit them in the file editor.';
        }

        return new HtmlString(e($text));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exclude_save')
                ->label('Save')
                ->icon('tabler-device-floppy')
                ->color('primary')
                ->visible(fn () => $this->file !== null && $this->error === null)
                ->action(fn () => $this->save()),
            Action::make('exclude_undo')
                ->label('Undo last save')
                ->icon('tabler-arrow-back-up')
                ->color('gray')
                ->visible(fn () => $this->file !== null && $this->error === null && $this->hasBackup)
                ->tooltip('Puts back the file as it was before its latest save')
                ->requiresConfirmation()
                ->modalDescription('Swaps the file with the copy kept from before its latest save. Undo again to get the current text back.')
                ->action(fn () => $this->undo()),
            Action::make('exclude_reload')
                ->label('Reload')
                ->icon('tabler-refresh')
                ->color('warning')
                ->visible(fn () => $this->canSendCommands())
                ->tooltip('Runs /xc reload and /xv reload on the server')
                ->requiresConfirmation()
                ->modalDescription('Re-reads every xc and xv config file on the running server.')
                ->action(fn () => $this->reload()),
            Action::make('exclude_refresh')
                ->label('Refresh')
                ->icon('tabler-list-search')
                ->color('gray')
                ->action(function () {
                    $this->refreshList();
                    if ($this->file !== null) {
                        $this->open($this->file);
                    }
                }),
        ];
    }

    public function save(): void
    {
        if ($this->file === null) {
            return;
        }
        $rows = $this->rows();
        $result = ConfigForm::changes($rows, (array) $this->data);
        if ($result['errors'] !== []) {
            $labels = array_map(fn ($f) => $rows[(int) substr($f, 1)]['key'] ?? $f, array_keys($result['errors']));
            Notification::make()->title('Nothing saved')->body(implode("\n", array_map(fn ($f, $m) => ($rows[(int) substr($f, 1)]['key'] ?? $f) . ': ' . $m, array_keys($result['errors']), $result['errors'])))->danger()->send();

            return;
        }
        if ($result['ops'] === []) {
            Notification::make()->title('No changes')->info()->send();

            return;
        }
        try {
            $files = app(ConfigFiles::class);
            // apply to the file as it is now, so other edits made meanwhile are kept
            $fresh = $files->read($this->server(), $this->file);
            $new = ConfigForm::apply($fresh, $result['ops']);
            try {
                $files->backup($this->server(), $this->file, $fresh);
            } catch (Throwable $exception) {
                throw new \RuntimeException('Couldn\'t keep a copy of the file first: ' . $exception->getMessage(), 0, $exception);
            }
            $files->write($this->server(), $this->file, $new);
        } catch (Throwable $exception) {
            Notification::make()->title('Couldn\'t save')->body($exception->getMessage())->danger()->send();

            return;
        }
        $this->unreloaded++;
        Notification::make()->title('Saved')->body(count($result['ops']) . ' change(s) in ' . basename($this->file) . '. Reload to apply them on the running server.')->success()->send();
        $this->open($this->file);
    }

    /** Swaps the file with the copy from before its latest save, so a second undo is a redo. */
    public function undo(): void
    {
        if ($this->file === null) {
            return;
        }
        try {
            $files = app(ConfigFiles::class);
            $previous = $files->readBackup($this->server(), $this->file);
            if ($previous === null) {
                Notification::make()->title('Nothing to undo')->body('There is no earlier copy of this file.')->warning()->send();
                $this->hasBackup = false;

                return;
            }
            $current = $files->read($this->server(), $this->file);
            $files->backup($this->server(), $this->file, $current);
            $files->write($this->server(), $this->file, $previous);
        } catch (Throwable $exception) {
            Notification::make()->title('Couldn\'t undo')->body($exception->getMessage())->danger()->send();

            return;
        }
        $this->unreloaded++;
        Notification::make()->title('Restored')->body(basename($this->file) . ' is back to the copy from before its latest save. Reload to apply it on the running server.')->success()->send();
        $this->open($this->file);
    }

    /** Reload runs console commands, so it needs the console permission on top of file access. */
    private function canSendCommands(): bool
    {
        return (bool) user()?->can(SubuserPermission::ControlConsole, $this->server());
    }

    public function reload(): void
    {
        if (!$this->canSendCommands()) {
            Notification::make()->title('Not allowed')->body('You need the console permission to reload.')->danger()->send();

            return;
        }
        $commands = ['xc reload', 'xv reload'];
        try {
            $this->server()->send($commands);
            $this->unreloaded = 0;
            Notification::make()->title('Reloading')->body('Sent /xc reload and /xv reload.')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Couldn\'t reload')->body('Is the server running? ' . $exception->getMessage())->danger()->send();
        }
    }
}
