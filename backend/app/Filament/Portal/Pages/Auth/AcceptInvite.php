<?php

namespace App\Filament\Portal\Pages\Auth;

use App\Models\User;
use App\Portal\PortalHosts;
use App\Portal\Sections\SectionMembers;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * Where an invite link at /invite/{token}?email=… lands: the invited person chooses a password
 * and is signed in. The link is single-use and lasts as long as the `invites` broker allows.
 */
class AcceptInvite extends SimplePage
{
    use WithRateLimiting;

    public const ROUTE = 'auth.invite';

    public const EXPIRED_MESSAGE = 'This invite link has expired. Ask the person who invited you to send a new one.';

    #[Locked]
    public ?string $email = null;

    #[Locked]
    public ?string $token = null;

    public ?string $password = '';

    public ?string $passwordConfirmation = '';

    #[Locked]
    public bool $expired = true;

    #[Unexposed]
    public function mount(#[SensitiveParameter] ?string $token = null): void
    {
        $this->token = $token;
        $this->email = Str::lower(trim((string) request()->query('email')));
        $this->expired = $this->inviteUser() === null;

        $this->form->fill(['email' => $this->email]);
    }

    #[Exposed]
    public function acceptInvite(): mixed
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title(__('filament-panels::auth/pages/login.notifications.throttled.title', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => $exception->minutesUntilAvailable,
                ]))
                ->danger()
                ->send();

            return null;
        }

        if ($this->inviteUser() === null) {
            $this->expired = true;

            return null;
        }

        $data = $this->form->getState();
        $signedIn = null;

        $status = Password::broker(SectionMembers::BROKER)->reset(
            ['email' => $this->email, 'token' => $this->token, 'password' => $data['password']],
            function (User $user) use ($data, &$signedIn): void {
                $user->forceFill([
                    'password' => Hash::make($data['password']),
                    'remember_token' => Str::random(60),
                ])->save();

                $signedIn = $user;
            },
        );

        if ($status !== Password::PASSWORD_RESET || $signedIn === null) {
            $this->expired = true;

            return null;
        }

        Filament::auth()->login($signedIn);
        session()->regenerate();

        return redirect()->to(PortalHosts::homeUrl());
    }

    /** The invited person, while the link is valid, they have not joined yet and can still reach the portal. */
    private function inviteUser(): ?User
    {
        if (blank($this->token) || blank($this->email)) {
            return null;
        }

        $user = User::query()->where('email', $this->email)->first();

        if ($user === null || ! app(SectionMembers::class)->isPending($user) || ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
            return null;
        }

        return Password::broker(SectionMembers::BROKER)->tokenExists($user, $this->token) ? $user : null;
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('email')
                ->label('Email address')
                ->disabled()
                ->dehydrated(false),
            TextInput::make('password')
                ->label('Password')
                ->password()
                ->autocomplete('new-password')
                ->revealable(filament()->arePasswordsRevealable())
                ->required()
                ->rule(PasswordRule::default())
                ->same('passwordConfirmation')
                ->validationAttribute('password')
                ->autofocus(),
            TextInput::make('passwordConfirmation')
                ->label('Confirm password')
                ->password()
                ->autocomplete('new-password')
                ->revealable(filament()->arePasswordsRevealable())
                ->required()
                ->dehydrated(false),
        ]);
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return $this->expired ? 'Invite link expired' : 'Set your password';
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return $this->getTitle();
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        if ($this->expired) {
            return $schema->components([Text::make(self::EXPIRED_MESSAGE)]);
        }

        return $schema->components([$this->getFormContentComponent()]);
    }

    #[Unexposed]
    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('acceptInvite')
            ->footer([
                Actions::make([
                    Action::make('acceptInvite')->label('Set password and sign in')->submit('acceptInvite'),
                ])
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth()
                    ->key('form-actions'),
            ]);
    }
}
