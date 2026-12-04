<?php

namespace App\Filament\Pages;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Models\Integration;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\RoleCapabilities;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Role;
use UnitEnum;

/**
 * Super admin only: connect external services (today Microsoft 365 sign-in), each in its own section.
 */
class Integrations extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Integrations';

    protected static ?string $title = 'Integrations';

    protected static ?string $slug = 'integrations';

    protected static ?int $navigationSort = 2;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = [];

        foreach (app(IntegrationRegistry::class)->signIn() as $key => $integration) {
            $stored = Integration::for($key);
            $credentials = $stored->safeCredentials();

            $state[$key] = [
                'enabled' => $stored->enabled,
                'credentials' => [
                    'client_id' => $credentials['client_id'] ?? null,
                    'client_secret' => null,
                    'secret_expires_at' => $credentials['secret_expires_at'] ?? null,
                ],
                'settings' => $stored->settings ?? [],
                'redirect_sign_in' => route('socialite.filament.admin.oauth.callback', ['provider' => $key]),
                'redirect_link' => route('filament.admin.integrations.link.callback', ['provider' => $key]),
            ];
        }

        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];

        foreach (app(IntegrationRegistry::class)->signIn() as $key => $integration) {
            $sections[] = $this->integrationSection($key, $integration);
        }

        return $schema->operation('edit')->statePath('data')->components($sections);
    }

    private function integrationSection(string $key, SignInIntegration $integration): Section
    {
        $enabled = fn (Get $get): bool => (bool) $get('enabled');
        $hasSecret = filled(Integration::for($key)->safeCredentials()['client_secret'] ?? null);

        return Section::make($integration->label())
            ->statePath($key)
            ->schema([
                Toggle::make('enabled')
                    ->label('Enable sign-in with '.$integration->label())
                    ->live(),

                TextInput::make('credentials.client_id')
                    ->label('Client ID')
                    ->required($enabled),

                TextInput::make('credentials.client_secret')
                    ->label('Client secret')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->required(fn (Get $get): bool => $enabled($get) && ! $hasSecret)
                    ->helperText($hasSecret
                        ? 'Set. Leave blank to keep the current secret.'
                        : 'Not set.'),

                DatePicker::make('credentials.secret_expires_at')
                    ->label('Secret expires on')
                    ->helperText(function (Get $get): ?string {
                        $date = $get('credentials.secret_expires_at');

                        return filled($date) && Carbon::parse($date)->lte(now()->addDays(30)->endOfDay())
                            ? 'Warning: this secret expires within 30 days or has already expired. Create a new one in Entra and enter it above.'
                            : 'Optional. A warning shows within 30 days of this date.';
                    })
                    ->live(),

                ...$integration->identityFormComponents(),

                TagsInput::make('settings.domains')
                    ->label('Allowed email domains')
                    ->helperText('Only these email domains may sign in. Leave empty to allow any account from the allowed tenants.')
                    ->nestedRecursiveRules(['regex:/^@?[a-z0-9-]+(\\.[a-z0-9-]+)+$/i'])
                    ->dehydrateStateUsing(fn (?array $state): array => collect($state)
                        ->map(fn (string $domain) => strtolower(ltrim(trim($domain), '@')))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all())
                    ->required(fn (Get $get): bool => $enabled($get)
                        && (bool) $get('settings.auto_register')
                        && RoleCapabilities::canEdit(Role::find($get('settings.default_role_id')))),

                Toggle::make('settings.auto_register')
                    ->label('Create accounts on first sign-in')
                    ->live(),

                Select::make('settings.default_role_id')
                    ->label('Default role for new users')
                    ->options(fn (): array => Role::query()
                        ->where('name', '!=', config('filament-shield.super_admin.name'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->live()
                    ->required(fn (Get $get): bool => $enabled($get) && (bool) $get('settings.auto_register'))
                    ->helperText('Domains become required when this role can create, change or delete content, so a stranger with a matching tenant account cannot get editing rights.'),

                TextInput::make('redirect_sign_in')
                    ->label('Sign-in redirect URI')
                    ->readOnly()
                    ->dehydrated(false)
                    ->copyable(),

                TextInput::make('redirect_link')
                    ->label('Profile linking redirect URI')
                    ->helperText('Register both URIs in the '.$integration->label().' app.')
                    ->readOnly()
                    ->dehydrated(false)
                    ->copyable(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save integrations')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ])->key('form-actions'),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        foreach (array_keys(app(IntegrationRegistry::class)->signIn()) as $key) {
            $input = $state[$key];
            $integration = Integration::for($key);
            $stored = $integration->safeCredentials();

            // Unreadable stored credentials (rotated APP_KEY): forget them, or Eloquent's
            // dirty check would try to decrypt them while saving the new ones.
            if ($stored === [] && $integration->exists) {
                $integration->setRawAttributes(['credentials' => null] + $integration->getAttributes(), true);
            }

            $secret = $input['credentials']['client_secret'] ?? null;

            $integration->fill([
                'enabled' => (bool) $input['enabled'],
                'credentials' => [
                    'client_id' => $input['credentials']['client_id'] ?? null,
                    'client_secret' => filled($secret) ? $secret : ($stored['client_secret'] ?? null),
                    'secret_expires_at' => $input['credentials']['secret_expires_at'] ?? null,
                ],
                'settings' => $input['settings'] ?? [],
            ])->save();
        }

        $this->mount();

        Notification::make()
            ->success()
            ->title('Integrations saved')
            ->send();
    }
}
