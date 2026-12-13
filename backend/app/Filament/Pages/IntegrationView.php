<?php

namespace App\Filament\Pages;

use App\Integrations\Contracts\MailIntegration;
use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\IntegrationStatus;
use App\Integrations\Mail\GraphErrorMessage;
use App\Integrations\Mail\IntegrationMailTransport;
use App\Integrations\Mail\TestEmail;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Role;
use Throwable;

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
                    <x-filament::badge color="danger" :tooltip="$expiryTooltip">Secret expires soon</x-filament::badge>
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
            'expiryTooltip' => $this->mailDefinition() === null
                ? 'Sign-in stops working when the secret expires.'
                : 'Sign-in and email stop working when the secret expires.',
        ]));
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('turnOn')
                ->label('Turn on sign-in')
                ->color('success')
                ->visible(fn (): bool => $this->status() === IntegrationStatus::Off)
                ->action(fn () => $this->switchTo(true)),

            Action::make('turnOff')
                ->label('Turn off sign-in')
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
                        fn (): array => $this->withInstructions('connection', SignInForm::connection($this->stored(), $definition)),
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
                        fn (): array => $this->withInstructions('access', SignInForm::access($definition, $this->stored())),
                        fn (Integration $stored): array => [
                            'settings' => Arr::except($stored->settings ?? [], ['auto_register', 'default_role_id']),
                        ],
                    ),
                ])
                ->columns(2)
                ->schema([
                    TextEntry::make('access_summary')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->state(fn (): string => $definition->accessSummary($this->stored())),
                ]),

            Section::make('New users')
                ->key('newUsers')
                ->afterHeader([
                    $this->editAction(
                        'Edit new users',
                        fn (): array => $this->withInstructions('new_users', SignInForm::newUsers($this->stored())),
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

            $this->emailSection(),

            Section::make('Redirect URIs')
                ->key('redirectUris')
                ->description('All must be registered as Web redirect URIs in the provider\'s app registration.')
                ->schema([
                    TextEntry::make('redirect_sign_in')
                        ->label('Sign-in')
                        ->state(fn (): string => route('socialite.filament.admin.oauth.callback', ['provider' => $this->integration]))
                        ->copyable(),

                    TextEntry::make('redirect_link')
                        ->label('Profile linking')
                        ->state(fn (): string => route('filament.admin.integrations.link.callback', ['provider' => $this->integration]))
                        ->copyable(),

                    TextEntry::make('redirect_portal')
                        ->label('Portal sign-in')
                        ->state(fn (): string => route('socialite.filament.portal.oauth.callback', ['provider' => $this->integration]))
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
     * Email: the sender settings, the last send's outcome, a test send, and email's own on/off
     * switch (separate from sign-in's). Hidden for integrations that can't send mail.
     */
    private function emailSection(): Section
    {
        return Section::make('Email')
            ->key('email')
            ->visible(fn (): bool => $this->mailDefinition() !== null)
            ->description('Admin emails such as password resets are sent from this mailbox when email is on.')
            ->afterHeader([
                $this->editAction(
                    'Edit email',
                    fn (): array => [
                        TextInput::make('settings.mail_from_address')
                            ->label('Sender address')
                            ->required()
                            ->helperText('The mailbox email is sent from, e.g. a shared mailbox such as noreply@example.org.'),

                        TextInput::make('settings.mail_from_name')
                            ->label('Sender name')
                            ->maxLength(100)
                            ->helperText('Leave blank to use the site name.'),

                        TextInput::make('settings.mail_tenant')
                            ->label('Tenant ID')
                            ->helperText('Directory (tenant) ID of the sender mailbox. Filled in when only one tenant can sign in.'),
                    ],
                    fn (Integration $stored): array => ['settings' => [
                        'mail_from_address' => $stored->settings['mail_from_address'] ?? null,
                        'mail_from_name' => $stored->settings['mail_from_name'] ?? null,
                        'mail_tenant' => $this->mailDefinition()?->mailTenant($stored),
                    ]],
                ),

                Action::make('sendTestEmail')
                    ->label('Send test email')
                    ->link()
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->disabled(fn (): bool => ! $this->mailIsSetUp())
                    ->tooltip(fn (): ?string => $this->mailIsSetUp() ? null : 'Add a sender first')
                    ->action(function (): void {
                        abort_unless(static::canAccess(), 403);

                        if ($this->sendTestEmail()) {
                            Notification::make()
                                ->success()
                                ->title('Test email sent to '.auth()->user()->email)
                                ->send();
                        }
                    }),

                Action::make('turnOnMail')
                    ->label('Turn on email')
                    ->link()
                    ->color('success')
                    ->visible(fn (): bool => ! $this->mailIsOn())
                    ->disabled(fn (): bool => ! $this->mailIsSetUp())
                    ->tooltip(fn (): ?string => $this->mailIsSetUp() ? null : 'Add a sender first')
                    ->action(function (): void {
                        abort_unless(static::canAccess(), 403);

                        if (! $this->sendTestEmail()) {
                            return;
                        }

                        try {
                            $this->save(['settings' => ['mail_enabled' => true]]);
                        } catch (ValidationException) {
                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title('Email is on')
                            ->body('A test email was sent to '.auth()->user()->email.'.')
                            ->send();
                    }),

                Action::make('turnOffMail')
                    ->label('Turn off email')
                    ->link()
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Emails will stop being sent through '.$this->definition()->label().' until it is turned on again. The setup is kept.')
                    ->visible(fn (): bool => $this->mailIsOn())
                    ->action(function (): void {
                        abort_unless(static::canAccess(), 403);

                        try {
                            $this->save(['settings' => ['mail_enabled' => false]]);
                        } catch (ValidationException) {
                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title('Email is off')
                            ->send();
                    }),
            ])
            ->columns(2)
            ->schema([
                TextEntry::make('mail_mailer_warning')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->color('danger')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->visible(fn (): bool => $this->mailIsOn() && config('mail.default') !== IntegrationMailTransport::NAME)
                    ->state(fn (): string => 'MAIL_MAILER is set to “'.config('mail.default').'”, so the app’s emails don’t go through this integration. Set MAIL_MAILER='.IntegrationMailTransport::NAME.'.'),

                TextEntry::make('mail_status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (): string => match (true) {
                        ! $this->mailIsSetUp() => 'Not set up',
                        $this->mailIsOn() => 'On',
                        default => 'Off',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'On' => 'success',
                        'Off' => 'gray',
                        default => 'warning',
                    }),

                TextEntry::make('mail_sender')
                    ->label('Sender')
                    ->state(fn (): string => $this->senderSummary()),

                TextEntry::make('mail_tenant')
                    ->label('Tenant')
                    ->state(fn (): string => $this->mailDefinition()?->mailTenant($this->stored()) ?? '—'),

                TextEntry::make('mail_last_send')
                    ->label('Last send')
                    ->state(fn (): string => $this->lastSendSummary()['text'])
                    ->color(fn (): ?string => $this->lastSendSummary()['color'])
                    ->icon(fn (): ?Heroicon => $this->lastSendSummary()['icon']),

                Section::make('Error details')
                    ->key('mailLastError')
                    ->compact()
                    ->columnSpanFull()
                    ->visible(fn (): bool => $this->lastSendFailed())
                    ->schema([
                        TextEntry::make('mail_last_error')
                            ->hiddenLabel()
                            ->size(TextSize::Small)
                            ->color('danger')
                            ->extraAttributes(['style' => 'overflow-wrap: anywhere;'])
                            ->state(fn (): string => GraphErrorMessage::readable($this->stored()->mail_last_error ?? 'Unknown error')),
                    ]),

                Section::make('How to set up email')
                    ->key('mailInstructions')
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->columnSpanFull()
                    ->schema(fn (): array => [SignInForm::markdown($this->mailDefinition()?->mailInstructions() ?? '')]),
            ]);
    }

    /**
     * Sends a test email to the signed-in user through the integration, whether or not email is
     * switched on. Notifies and returns false when it can't be sent.
     */
    private function sendTestEmail(): bool
    {
        $config = $this->mailDefinition()?->mailConfig($this->stored(), ignoreSwitch: true);

        if ($config === null) {
            Notification::make()
                ->danger()
                ->title('Add a sender first')
                ->send();

            return false;
        }

        try {
            app(IntegrationMailTransport::class)->sendThroughGraph(TestEmail::toSymfony(auth()->user()->email, $config), $config);
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Test email failed')
                ->body(GraphErrorMessage::readable($exception->getMessage()))
                ->persistent()
                ->send();

            return false;
        } finally {
            $this->storedCache = null;
        }

        return true;
    }

    private function senderSummary(): string
    {
        $settings = $this->stored()->settings ?? [];
        $address = $settings['mail_from_address'] ?? null;

        if (blank($address)) {
            return 'Not set';
        }

        $name = $settings['mail_from_name'] ?? null;

        return filled($name) ? $name.' <'.$address.'>' : $address;
    }

    /**
     * The most recent send's outcome: a failure while it is newer than the last success.
     *
     * @return array{text: string, color: ?string, icon: ?Heroicon}
     */
    private function lastSendSummary(): array
    {
        $stored = $this->stored();
        $success = $stored->mail_last_success_at;
        $failure = $stored->mail_last_failure_at;

        if ($this->lastSendFailed()) {
            return [
                'text' => 'Last failure: '.$this->formatTime($failure),
                'color' => 'danger',
                'icon' => Heroicon::OutlinedXCircle,
            ];
        }

        if ($success !== null) {
            return [
                'text' => 'Last successful: '.$this->formatTime($success),
                'color' => 'success',
                'icon' => Heroicon::OutlinedCheckCircle,
            ];
        }

        return ['text' => 'No emails sent yet', 'color' => null, 'icon' => null];
    }

    /** Whether the most recent send failed, i.e. the last failure is newer than the last success. */
    private function lastSendFailed(): bool
    {
        $success = $this->stored()->mail_last_success_at;
        $failure = $this->stored()->mail_last_failure_at;

        return $failure !== null && ($success === null || $failure->gt($success));
    }

    private function formatTime(Carbon $time): string
    {
        return $time->copy()->timezone(config('app.timezone'))->format('j M Y, H:i');
    }

    private function mailDefinition(): ?MailIntegration
    {
        return app(IntegrationRegistry::class)->mailFor($this->integration);
    }

    private function mailIsSetUp(): bool
    {
        return (bool) $this->mailDefinition()?->mailIsSetUp($this->stored());
    }

    private function mailIsOn(): bool
    {
        return (bool) ($this->stored()->settings['mail_enabled'] ?? false);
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

    /**
     * @param  array<int, Component>  $components
     * @return array<int, Component>
     */
    private function withInstructions(string $key, array $components): array
    {
        $section = SignInForm::instructionsSection($this->definition(), $key, open: false);

        return $section === null ? $components : [$section, ...$components];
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
