<?php

namespace Ginjer\Network\Filament\Admin\Resources\Networks\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Ginjer\Network\Filament\Admin\Resources\Networks\NetworkResource;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\Proxy\MiniMessage;
use Ginjer\Network\Services\Proxy\ProxyBranding;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * What players see in their server list: the proxy's message and icon.
 *
 * @property Network $record
 */
class NetworkBrandingPage extends Page
{
    use Concerns\ChecksNetworkAccess;
    use InteractsWithRecord;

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
        return $this->record->name . ': server list';
    }

    public function getSubheading(): ?string
    {
        return 'The message and icon players see when they add the server (the proxy\'s velocity.toml and server-icon.png). Saving reloads the proxy\'s configuration, which doesn\'t disconnect anyone.';
    }

    private static function box(string $inner): string
    {
        return '<div style="background:#2a2a2a;border:2px solid #555;border-radius:4px;padding:10px 12px;font-family:ui-monospace,Menlo,monospace;font-size:15px;line-height:1.45;color:#aaaaaa;min-height:2.9em">' . $inner . '</div>';
    }

    protected function getHeaderActions(): array
    {
        $branding = app(ProxyBranding::class);

        return [
            Action::make('exclude_back')
                ->label('Back to the network')
                ->icon('tabler-arrow-left')
                ->color('gray')
                ->url(fn () => NetworkResource::getUrl('edit', ['record' => $this->record])),
            Action::make('exclude_motd')
                ->label('Change the message')
                ->icon('tabler-message-2')
                ->disabled(fn () => $this->record->maintenance)
                ->tooltip(fn () => $this->record->maintenance ? 'Maintenance mode is on and has its own message' : null)
                ->fillForm(function () use ($branding) {
                    $proxy = ProxyBranding::proxy($this->record);

                    return ['motd' => $proxy ? ($branding->motd($proxy) ?? '') : ''];
                })
                ->schema([
                    Textarea::make('motd')->label('Message')->rows(2)->required()->live(debounce: 300)
                        ->helperText('MiniMessage: <red>, <#09add3>, <bold>, <italic>, <underlined>, <reset>. Two lines at most; press Enter for the second.'),
                    Placeholder::make('preview')->label('Preview')
                        ->content(fn (Get $get) => new HtmlString(self::box(MiniMessage::html((string) $get('motd'))))),
                ])
                ->modalSubmitActionLabel('Save and reload')
                ->action(function (array $data) use ($branding) {
                    try {
                        $branding->setMotd($this->record, (string) $data['motd']);
                        NetworkLog::record($this->record, 'settings', 'Server list message changed', (string) $data['motd']);
                        Notification::make()->title('Message changed')->body('The proxy reloaded its configuration.')->success()->send();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Not changed')->body($exception->getMessage())->danger()->send();
                    }
                }),
            Action::make('exclude_icon')
                ->label('Upload an icon')
                ->icon('tabler-photo')
                ->color('gray')
                ->modalDescription('A PNG, exactly 64 by 64 pixels.')
                ->schema([
                    FileUpload::make('icon')->label('Icon')->image()->acceptedFileTypes(['image/png'])->maxSize(256)->storeFiles(false)->required(),
                ])
                ->modalSubmitActionLabel('Upload and reload')
                ->action(function (array $data) use ($branding) {
                    try {
                        $file = $data['icon'];
                        $bytes = is_object($file) && method_exists($file, 'get') ? (string) $file->get() : '';
                        $branding->setIcon($this->record, $bytes);
                        NetworkLog::record($this->record, 'settings', 'Server list icon changed');
                        Notification::make()->title('Icon changed')->body('The proxy reloaded. Players see it after they refresh their server list.')->success()->send();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Not changed')->body($exception->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $branding = app(ProxyBranding::class);
        $proxy = ProxyBranding::proxy($this->record);
        $html = '<p>This network has no proxy.</p>';
        if ($proxy !== null) {
            try {
                $motd = $branding->motd($proxy);
                $icon = null;
                try {
                    $bytes = (string) app(\App\Repositories\Daemon\DaemonFileRepository::class)->setServer($proxy)->getContent(ProxyBranding::ICON, ProxyBranding::MAX_ICON_BYTES);
                    $icon = ProxyBranding::checkIcon($bytes) !== null ? 'data:image/png;base64,' . base64_encode($bytes) : null;
                } catch (FileNotFoundException) {
                    // none yet
                }
                $html = '<div style="display:flex;gap:14px;align-items:flex-start"><div style="width:64px;height:64px;border:2px solid #555;border-radius:4px;background:#2a2a2a;flex:none;overflow:hidden">'
                    . ($icon ? '<img src="' . e($icon) . '" width="64" height="64" alt="">' : '<div style="padding:18px 4px;text-align:center;font-size:11px;opacity:.6">no icon</div>') . '</div>'
                    . '<div style="flex:1">' . self::box($motd === null ? '<i>No message found in velocity.toml.</i>' : MiniMessage::html($motd))
                    . ($this->record->maintenance ? '<p style="margin-top:8px;color:#f59e0b">Maintenance mode is on: the server list shows its message until maintenance ends.</p>' : '') . '</div></div>';
            } catch (Throwable $exception) {
                $html = '<p style="color:#ef4444">Couldn\'t read the proxy: ' . e($exception->getMessage()) . '</p>';
            }
        }

        return $schema->components([Section::make('As players see it')->schema([Html::make(new HtmlString($html))])]);
    }
}
