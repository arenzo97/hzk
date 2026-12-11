<?php

namespace App\Filament\Pages;

use App\Integrations\Facebook\FacebookConnection;
use App\Integrations\Facebook\FacebookGraphException;
use App\Integrations\Facebook\FacebookIntegration;
use App\Integrations\IntegrationStatus;
use App\Integrations\SignIn\SignInForm;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Super admin only: the Project Hezekiah Facebook integration in three sections (Meta app,
 * Connection, Pages). Unlike sign-in integrations it has its own data, so it is not an IntegrationView.
 */
class FacebookSettings extends Page
{
    protected static ?string $slug = 'integrations/facebook/settings';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Facebook';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'integrations.facebook.settings';
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getHeading(): string|Htmlable
    {
        $facebook = $this->facebook();
        $status = $facebook->status($this->stored());

        return new HtmlString(Blade::render(<<<'BLADE'
            <span style="display: inline-flex; align-items: center; gap: .75rem; flex-wrap: wrap;">
                <img src="{{ $logo }}" alt="Facebook logo" style="width: 2rem; height: 2rem; object-fit: contain;">
                <span>Facebook</span>
                <x-filament::badge :color="$color">{{ $status }}</x-filament::badge>
            </span>
            BLADE, [
            'logo' => $facebook->logo(),
            'status' => $status->value,
            'color' => match ($status) {
                IntegrationStatus::On => 'success',
                IntegrationStatus::Off => 'gray',
                IntegrationStatus::NotSetUp => 'warning',
            },
        ]));
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('turnOn')
                ->label('Turn on')
                ->color('success')
                ->visible(fn (): bool => $this->status() === IntegrationStatus::Off)
                ->action(fn () => $this->switchTo(true)),

            Action::make('turnOff')
                ->label('Turn off')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Facebook posts stop showing on the website until this is turned on again. The connection is kept.')
                ->visible(fn (): bool => $this->status() === IntegrationStatus::On)
                ->action(fn () => $this->switchTo(false)),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Meta app')
                ->key('metaApp')
                ->afterHeader([$this->editAppAction()])
                ->columns(2)
                ->schema([
                    Section::make('Where to find this')
                        ->key('instructions')
                        ->collapsible()
                        ->collapsed()
                        ->compact()
                        ->columnSpanFull()
                        ->schema([SignInForm::markdown($this->instructions())]),

                    TextEntry::make('redirect_uri')
                        ->label('Redirect URI')
                        ->columnSpanFull()
                        ->state(fn (): string => $this->redirectUri())
                        ->copyable(),

                    TextEntry::make('app_id')
                        ->label('App ID')
                        ->state(fn (): string => (string) ($this->stored()->settings['app_id'] ?? '—')),

                    TextEntry::make('config_id')
                        ->label('Configuration ID')
                        ->state(fn (): string => (string) ($this->stored()->settings['config_id'] ?? '—')),

                    TextEntry::make('app_secret')
                        ->label('App secret')
                        ->state(fn (): string => filled($this->stored()->safeCredentials()['app_secret'] ?? null) ? 'Saved' : 'Not set'),
                ]),

            Section::make('Connection')
                ->key('connection')
                ->afterHeader([
                    Action::make('connect')
                        ->label(fn (): string => $this->facebook()->isConnected($this->stored()) ? 'Reconnect' : 'Connect with Facebook')
                        ->icon(Heroicon::OutlinedLink)
                        ->link()
                        ->url(fn (): string => route('filament.admin.integrations.facebook.connect'))
                        ->visible(fn (): bool => $this->facebook()->appIsSetUp($this->stored())),

                    Action::make('refresh')
                        ->label('Refresh pages')
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->link()
                        ->visible(fn (): bool => $this->facebook()->isConnected($this->stored()))
                        ->action(fn () => $this->refreshPages()),

                    Action::make('disconnect')
                        ->label('Disconnect')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->link()
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('Facebook posts stop showing on the website. Pages keep their labels and links, so they work again after reconnecting.')
                        ->visible(fn (): bool => $this->facebook()->isConnected($this->stored()))
                        ->action(fn () => $this->disconnect()),
                ])
                ->columns(2)
                ->schema([
                    TextEntry::make('connected')
                        ->label('Connected')
                        ->state(fn (): string => $this->connectionSummary()),

                    TextEntry::make('page_count')
                        ->label('Pages available')
                        ->state(fn (): string => (string) FacebookPage::query()->available()->count()),
                ]),

            Section::make('Pages')
                ->key('pages')
                ->schema([
                    View::make('filament.pages.facebook-pages')
                        ->viewData(fn (): array => [
                            'pages' => FacebookPage::query()->with('pages:id,title,facebook_page_id')->orderBy('name')->get(),
                        ]),
                ]),
        ]);
    }

    public function editLabelAction(): Action
    {
        return Action::make('editLabel')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->link()
            ->modalHeading('Edit label')
            ->modalSubmitActionLabel('Save')
            ->schema([
                TextInput::make('label')
                    ->label('Label')
                    ->maxLength(100)
                    ->helperText('Shown to visitors. Leave blank to use the Facebook name.'),
            ])
            ->fillForm(fn (array $arguments): array => ['label' => FacebookPage::find($arguments['page'] ?? null)?->label])
            ->action(function (array $data, array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $page = FacebookPage::findOrFail($arguments['page'] ?? null);
                $page->update(['label' => filled(trim((string) $data['label'])) ? trim($data['label']) : null]);

                Notification::make()->success()->title('Saved')->send();
            });
    }

    private function editAppAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->link()
            ->modalHeading('Edit Meta app')
            ->modalSubmitActionLabel('Save')
            ->schema(fn (): array => [
                TextInput::make('app_id')->label('App ID')->required()->maxLength(100),

                TextInput::make('app_secret')
                    ->label('App secret')
                    ->password()
                    ->revealable()
                    ->required(fn (): bool => blank($this->stored()->safeCredentials()['app_secret'] ?? null))
                    ->helperText('Leave blank to keep the saved secret.'),

                TextInput::make('config_id')
                    ->label('Login for Business configuration ID')
                    ->required()
                    ->maxLength(100),
            ])
            // The secret is never sent back to the browser.
            ->fillForm(fn (): array => [
                'app_id' => $this->stored()->settings['app_id'] ?? null,
                'app_secret' => null,
                'config_id' => $this->stored()->settings['config_id'] ?? null,
            ])
            ->action(function (array $data): void {
                abort_unless(static::canAccess(), 403);

                $row = $this->stored();
                $credentials = $row->safeCredentials();
                $secret = trim((string) ($data['app_secret'] ?? ''));

                if ($secret !== '') {
                    $credentials['app_secret'] = $secret;
                }

                $row->fill([
                    'settings' => [
                        ...($row->settings ?? []),
                        'app_id' => trim((string) $data['app_id']),
                        'config_id' => trim((string) $data['config_id']),
                    ],
                    'credentials' => $credentials,
                ])->save();

                Notification::make()->success()->title('Saved')->send();
            });
    }

    private function refreshPages(): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            $count = app(FacebookConnection::class)->refreshPages();
        } catch (FacebookGraphException $e) {
            Notification::make()->danger()->title('Could not refresh Pages')->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title('Found '.$count.' Facebook '.Str::plural('Page', $count))->send();
    }

    private function disconnect(): void
    {
        abort_unless(static::canAccess(), 403);

        app(FacebookConnection::class)->disconnect();

        Notification::make()->success()->title('Facebook disconnected')->send();
    }

    private function switchTo(bool $enabled): void
    {
        abort_unless(static::canAccess(), 403);

        $this->stored()->forceFill(['enabled' => $enabled])->save();

        Notification::make()->success()->title('Facebook is '.($enabled ? 'on' : 'off'))->send();
    }

    private function connectionSummary(): string
    {
        $settings = $this->stored()->settings ?? [];

        if (! $this->facebook()->isConnected($this->stored()) || blank($settings['connected_at'] ?? null)) {
            return 'Not connected';
        }

        $at = Carbon::parse($settings['connected_at'])->timezone(config('app.timezone'))->format('j M Y, H:i');
        $by = User::find($settings['connected_by'] ?? null)?->name;

        return $by === null ? $at : $at.' by '.$by;
    }

    private function instructions(): string
    {
        $uri = $this->redirectUri();

        return <<<MD
            1. In Meta for Developers, create a **Business** app owned by your organisation's business portfolio.
            2. Add **Facebook Login for Business** and create a configuration with:
               - token type: **System-user access token**
               - expiry: **Never**
               - assets: **Pages**
               - permissions: `pages_show_list`, `pages_read_engagement`
            3. Add this redirect URI to **Valid OAuth Redirect URIs**: `{$uri}`
            4. Copy the App ID, App secret and configuration ID into the fields here.
            5. The app can stay in **Development** mode. The person who clicks Connect needs a role on the app and admin access to the business portfolio.
            MD;
    }

    private function redirectUri(): string
    {
        return route('filament.admin.integrations.facebook.callback');
    }

    private function status(): IntegrationStatus
    {
        return $this->facebook()->status($this->stored());
    }

    private function facebook(): FacebookIntegration
    {
        return app(FacebookIntegration::class);
    }

    private function stored(): Integration
    {
        return $this->facebook()->stored();
    }
}
