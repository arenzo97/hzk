<?php

namespace App\Filament\Pages;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\IntegrationStatus;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Role;

/**
 * Super admin only: one set-up integration, shown in read-only sections. Each section has an
 * Edit modal with the matching SignInForm group; IntegrationSettingsWriter saves it, merged
 * over the stored values, so cross-section rules are checked against what is saved.
 */
class IntegrationView extends Page
{
    protected static ?string $slug = 'integrations/{integration}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $integration = '';

    private ?Integration $storedCache = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'integrations.view';
    }

    public function mount(string $integration): void
    {
        abort_unless(static::canAccess(), 403);
        abort_if(app(IntegrationRegistry::class)->signInFor($integration) === null, 404);

        $this->integration = $integration;

        if ($this->status() === IntegrationStatus::NotSetUp) {
            $this->redirect(IntegrationSetup::getUrl(['integration' => $integration]));
        }
    }

    public function getTitle(): string|Htmlable
    {
        return app(IntegrationRegistry::class)->signInFor($this->integration)?->label() ?? 'Integration';
    }

    public function getHeading(): string|Htmlable
    {
        $definition = $this->definition();
        $status = $this->status();

        return new HtmlString(Blade::render(<<<'BLADE'
            <span style="display: inline-flex; align-items: center; gap: .75rem; flex-wrap: wrap;">
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $label }} logo" style="width: 2rem; height: 2rem; object-fit: contain;">
                @elseif ($icon)
                    <x-filament::icon :icon="$icon" style="width: 2rem; height: 2rem;" />
                @endif
                <span>{{ $label }}</span>
                <x-filament::badge :color="$color">{{ $status }}</x-filament::badge>
                @if ($expiresSoon)
                    <x-filament::badge color="danger">Secret expires soon</x-filament::badge>
                @endif
            </span>
            BLADE, [
            'logo' => $definition->logo(),
            'icon' => $definition->icon() ?? 'heroicon-o-puzzle-piece',
            'label' => $definition->label(),
            'status' => $status->value,
            'color' => match ($status) {
                IntegrationStatus::On => 'success',
                IntegrationStatus::Off => 'gray',
                IntegrationStatus::NotSetUp => 'warning',
            },
            'expiresSoon' => $this->stored()->secretExpiresSoon(),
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
                ->modalDescription('Nobody can sign in with this integration until it is turned on again. The setup is kept.')
                ->visible(fn (): bool => $this->status() === IntegrationStatus::On)
                ->action(fn () => $this->switchTo(false)),

            Action::make('runSetup')
                ->label('Run setup again')
                ->color('gray')
                ->url(fn (): string => IntegrationSetup::getUrl(['integration' => $this->integration])),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $definition = $this->definition();

        return $schema->components([
            Section::make('Connection')
                ->key('connection')
                ->afterHeader([
                    $this->editAction(
                        'Edit connection',
                        fn (): array => SignInForm::connection($this->stored()),
                        fn (Integration $stored): array => ['credentials' => [
                            'client_id' => $stored->safeCredentials()['client_id'] ?? null,
                            // Never sent back to the browser: blank keeps the stored secret.
                            'client_secret' => null,
                            'secret_expires_at' => $stored->safeCredentials()['secret_expires_at'] ?? null,
                        ]],
                    ),
                ])
                ->columns(2)
                ->schema([
                    TextEntry::make('client_id')
                        ->label('Client ID')
                        ->state(fn (): string => (string) ($this->stored()->safeCredentials()['client_id'] ?? '—')),

                    TextEntry::make('client_secret')
                        ->label('Client secret')
                        ->state(fn (): string => $this->secretSummary()),
                ]),

            Section::make('Who can sign in')
                ->key('access')
                ->afterHeader([
                    $this->editAction(
                        'Edit who can sign in',
                        fn (): array => SignInForm::access($definition, $this->stored()),
                        fn (Integration $stored): array => [
                            'settings' => Arr::except($stored->settings ?? [], ['auto_register', 'default_role_id']),
                        ],
                    ),
                ])
                ->columns(2)
                ->schema([
                    TextEntry::make('tenants')
                        ->label('Tenants')
                        ->state(function (): string {
                            $count = count((array) ($this->stored()->settings['tenants'] ?? []));

                            return $count.' '.str('tenant')->plural($count);
                        }),

                    TextEntry::make('domains')
                        ->label('Email domains')
                        ->state(function (): string {
                            $domains = SignInForm::normaliseDomains((array) ($this->stored()->settings['domains'] ?? []));

                            return $domains === [] ? 'Any' : implode(', ', $domains);
                        }),
                ]),

            Section::make('New users')
                ->key('newUsers')
                ->afterHeader([
                    $this->editAction(
                        'Edit new users',
                        fn (): array => SignInForm::newUsers($this->stored()),
                        fn (Integration $stored): array => ['settings' => [
                            'auto_register' => (bool) ($stored->settings['auto_register'] ?? false),
                            'default_role_id' => $stored->settings['default_role_id'] ?? null,
                        ]],
                    ),
                ])
                ->columns(2)
                ->schema([
                    TextEntry::make('auto_register')
                        ->label('Create accounts on first sign-in')
                        ->state(fn (): string => ($this->stored()->settings['auto_register'] ?? false) ? 'Yes' : 'No'),

                    TextEntry::make('default_role')
                        ->label('Default role')
                        ->state(function (): string {
                            $roleId = $this->stored()->settings['default_role_id'] ?? null;

                            return (is_numeric($roleId) ? Role::find((int) $roleId)?->name : null) ?? '—';
                        }),
                ]),

            Section::make('Redirect URIs')
                ->key('redirectUris')
                ->description('Both must be registered as Web redirect URIs in the provider\'s app registration.')
                ->schema([
                    TextEntry::make('redirect_sign_in')
                        ->label('Sign-in')
                        ->state(fn (): string => route('socialite.filament.admin.oauth.callback', ['provider' => $this->integration]))
                        ->copyable(),

                    TextEntry::make('redirect_link')
                        ->label('Profile linking')
                        ->state(fn (): string => route('filament.admin.integrations.link.callback', ['provider' => $this->integration]))
                        ->copyable(),
                ]),

            Section::make('Linked users')
                ->key('linkedUsers')
                ->schema([
                    TextEntry::make('linked_users')
                        ->hiddenLabel()
                        ->state(function () use ($definition): string {
                            $count = SocialiteUser::query()->where('provider', $this->integration)->count();

                            return $count === 1
                                ? '1 user has linked their '.$definition->label().' account'
                                : $count.' users have linked their '.$definition->label().' account';
                        }),
                ]),
        ]);
    }

    /**
     * An Edit action for one section: a modal with one SignInForm group, pre-filled from the
     * stored values, saved through the writer.
     *
     * @param  \Closure(): array<int, Component>  $fields
     * @param  \Closure(Integration): array<string, mixed>  $fill
     */
    private function editAction(string $heading, \Closure $fields, \Closure $fill): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->link()
            ->modalHeading($heading)
            ->modalSubmitActionLabel('Save')
            ->schema($fields)
            ->fillForm(fn (): array => $fill($this->stored()))
            ->action(function (array $data, Schema $schema): void {
                abort_unless(static::canAccess(), 403);

                $this->save($data, $schema->getStatePath());

                Notification::make()
                    ->success()
                    ->title('Saved')
                    ->send();
            });
    }

    private function switchTo(bool $enabled): void
    {
        abort_unless(static::canAccess(), 403);

        $label = $this->definition()->label();

        try {
            $this->save(['enabled' => $enabled]);
        } catch (ValidationException) {
            return;
        }

        Notification::make()
            ->success()
            ->title($label.' is '.($enabled ? 'on' : 'off'))
            ->send();
    }

    /**
     * Saves through the writer. Its errors (keys like `settings.domains`, possibly for a field
     * that isn't in the open modal) are always shown in a notification, and re-thrown against
     * the modal's fields so the modal stays open with nothing saved.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function save(array $data, ?string $statePath = null): void
    {
        try {
            app(IntegrationSettingsWriter::class)->save($this->integration, $data);
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title('Changes not saved')
                ->body(implode(' ', array_unique(Arr::flatten($exception->errors()))))
                ->persistent()
                ->send();

            $messages = [];

            foreach ($exception->errors() as $key => $keyMessages) {
                $messages[filled($statePath) ? $statePath.'.'.$key : (string) $key] = $keyMessages;
            }

            throw ValidationException::withMessages($messages);
        } finally {
            $this->storedCache = null;
        }
    }

    private function secretSummary(): string
    {
        $credentials = $this->stored()->safeCredentials();

        if (blank($credentials['client_secret'] ?? null)) {
            return 'Not set';
        }

        $expires = $credentials['secret_expires_at'] ?? null;

        return filled($expires) ? 'Set (expires '.$expires.')' : 'Set';
    }

    private function status(): IntegrationStatus
    {
        return IntegrationStatus::for($this->stored(), $this->definition());
    }

    private function definition(): SignInIntegration
    {
        return app(IntegrationRegistry::class)->signInFor($this->integration)
            ?? abort(404);
    }

    private function stored(): Integration
    {
        return $this->storedCache ??= Integration::for($this->integration);
    }
}
