<?php

namespace App\Filament\Pages;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Role;

/**
 * Super admin only: the step-by-step setup of one integration. Nothing is saved until Finish;
 * then IntegrationSettingsWriter saves everything at once and "Turn on now" sets `enabled`.
 */
class IntegrationSetup extends Page
{
    protected static ?string $slug = 'integrations/{integration}/setup';

    protected static bool $shouldRegisterNavigation = false;

    /** Field state paths, relative to the form, that the writer's error keys map onto. */
    private const WRITER_ERROR_FIELDS = [
        'enabled' => 'turn_on',
    ];

    #[Locked]
    public string $integration = '';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'integrations.setup';
    }

    public function mount(string $integration): void
    {
        abort_unless(static::canAccess(), 403);
        abort_if(app(IntegrationRegistry::class)->signInFor($integration) === null, 404);

        $this->integration = $integration;

        $stored = $this->stored();
        $credentials = $stored->safeCredentials();
        $settings = $stored->settings ?? [];

        $this->form->fill([
            'redirect_sign_in' => route('socialite.filament.admin.oauth.callback', ['provider' => $integration]),
            'redirect_link' => route('filament.admin.integrations.link.callback', ['provider' => $integration]),
            'redirect_portal' => route('socialite.filament.portal.oauth.callback', ['provider' => $integration]),
            'credentials' => [
                'client_id' => $credentials['client_id'] ?? null,
                // Never sent back to the browser: blank keeps the stored secret.
                'client_secret' => null,
                'secret_expires_at' => $credentials['secret_expires_at'] ?? null,
            ],
            'settings' => [
                ...$settings,
                'auto_register' => (bool) ($settings['auto_register'] ?? false),
            ],
            // Re-running setup keeps the current on/off state; a first setup suggests on.
            'turn_on' => $this->definition()->isSetUp($stored) ? (bool) $stored->enabled : true,
        ]);
    }

    public function getTitle(): string|Htmlable
    {
        $label = app(IntegrationRegistry::class)->signInFor($this->integration)?->label();

        return $label === null ? 'Set up integration' : 'Set up '.$label;
    }

    public function form(Schema $schema): Schema
    {
        $definition = $this->definition();
        $stored = $this->stored();

        return $schema
            ->statePath('data')
            ->components([
                Wizard::make([
                    Step::make('Register the app')
                        ->schema([
                            SignInForm::markdown($definition->instructions()['register'] ?? 'Register an app for '.$definition->label().', then add all the redirect URIs below as Web redirect URIs.'),

                            TextInput::make('redirect_sign_in')
                                ->label('Sign-in redirect URI')
                                ->readOnly()
                                ->dehydrated(false)
                                ->copyable(),

                            TextInput::make('redirect_link')
                                ->label('Profile linking redirect URI')
                                ->readOnly()
                                ->dehydrated(false)
                                ->copyable(),

                            TextInput::make('redirect_portal')
                                ->label('Portal sign-in redirect URI')
                                ->readOnly()
                                ->dehydrated(false)
                                ->copyable(),
                        ]),

                    Step::make('Credentials')
                        ->schema($this->withInstructions('connection', SignInForm::connection($stored, $definition))),

                    Step::make('Who can sign in')
                        ->schema($this->withInstructions('access', SignInForm::access($definition, $stored))),

                    Step::make('New users')
                        ->schema($this->withInstructions('new_users', SignInForm::newUsers($stored))),

                    Step::make('Review')
                        ->schema([
                            TextEntry::make('review_client_id')
                                ->label('Client ID')
                                ->state(fn (Get $get): string => (string) ($get('credentials.client_id') ?: '—')),

                            TextEntry::make('review_secret')
                                ->label('Client secret')
                                ->state(fn (Get $get): string => filled($get('credentials.client_secret'))
                                    ? 'New secret entered'
                                    : 'Keep the current secret'),

                            TextEntry::make('review_expires')
                                ->label('Secret expires on')
                                ->state(fn (Get $get): string => (string) ($get('credentials.secret_expires_at') ?: 'Not set')),

                            TextEntry::make('review_tenants')
                                ->label('Allowed tenant IDs')
                                ->state(fn (Get $get): string => $this->listOrDash($get('settings.tenants'))),

                            TextEntry::make('review_domains')
                                ->label('Allowed email domains')
                                ->state(fn (Get $get): string => $this->listOrDash($get('settings.domains'), 'Any')),

                            TextEntry::make('review_new_users')
                                ->label('New users')
                                ->state(fn (Get $get): string => $get('settings.auto_register')
                                    ? 'Created on first sign-in as '.(Role::find($get('settings.default_role_id'))?->name ?? '—')
                                    : 'Not created automatically'),

                            Toggle::make('turn_on')
                                ->label('Turn on now')
                                ->helperText('Leave off to save the setup without letting anyone sign in yet.')
                                ->default(true),
                        ]),
                ])
                    ->submitAction(Action::make('finish')
                        ->label('Finish setup')
                        ->action('finish'))
                    ->alpineSubmitHandler('$wire.finish()')
                    ->contained(false),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    public function finish(): void
    {
        abort_unless(static::canAccess(), 403);

        $definition = $this->definition();

        try {
            $state = $this->form->getState();

            app(IntegrationSettingsWriter::class)->save($this->integration, [
                'enabled' => (bool) ($state['turn_on'] ?? false),
                'credentials' => $state['credentials'] ?? [],
                'settings' => $state['settings'] ?? [],
            ]);
        } catch (ValidationException $exception) {
            $this->reportErrors($exception);
        }

        Notification::make()
            ->success()
            ->title($definition->label().' is set up')
            ->send();

        $this->redirect(IntegrationView::getUrl(['integration' => $this->integration]));
    }

    /**
     * Writer errors use keys like `settings.domains` or `enabled`. Map them onto the form's
     * fields (they may sit on an earlier step), and always notify, so no error is silent.
     *
     * @throws ValidationException
     */
    private function reportErrors(ValidationException $exception): never
    {
        $messages = [];

        foreach ($exception->errors() as $key => $keyMessages) {
            $key = (string) $key;

            if (! str_starts_with($key, 'data.')) {
                $key = 'data.'.(self::WRITER_ERROR_FIELDS[$key] ?? $key);
            }

            $messages[$key] = $keyMessages;
        }

        Notification::make()
            ->danger()
            ->title('Setup not saved')
            ->body(implode(' ', array_unique(Arr::flatten($messages))))
            ->persistent()
            ->send();

        throw ValidationException::withMessages($messages);
    }

    /** @param mixed $values */
    private function listOrDash($values, string $empty = '—'): string
    {
        $values = array_filter((array) $values, fn ($value) => is_string($value) && $value !== '');

        return $values === [] ? $empty : implode(', ', $values);
    }

    /**
     * @param  array<int, Component>  $components
     * @return array<int, Component>
     */
    private function withInstructions(string $key, array $components): array
    {
        $section = SignInForm::instructionsSection($this->definition(), $key, open: true);

        return $section === null ? $components : [$section, ...$components];
    }

    private function definition(): SignInIntegration
    {
        return app(IntegrationRegistry::class)->signInFor($this->integration)
            ?? abort(404);
    }

    private function stored(): Integration
    {
        return Integration::for($this->integration);
    }
}
