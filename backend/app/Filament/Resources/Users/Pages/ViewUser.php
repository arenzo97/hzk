<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Notifications\NewUserNotifier;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->sendWelcomeAction(),
            EditAction::make(),
        ];
    }

    /**
     * Resends the "New user added" email to someone who hasn't signed in yet. The original
     * password can't be recovered (only its hash is stored), so it can optionally be replaced
     * with a new one that goes into the email. No copies go to the "Also send to" roles.
     */
    private function sendWelcomeAction(): Action
    {
        return Action::make('sendWelcome')
            ->label('Send welcome email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->visible(fn (): bool => $this->canSendWelcome())
            ->modalHeading('Send welcome email')
            ->modalDescription(fn (): string => 'Sends the "New user added" email to '.$this->user()->email.' again. Their current password can\'t be included, because it isn\'t stored readably.')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (): array => [
                'set_password' => false,
                'password' => Str::password(16, symbols: false),
            ])
            ->schema([
                Toggle::make('set_password')
                    ->label('Set a new password and include it')
                    ->helperText('Replaces their current password. Leave off if they sign in with Microsoft 365.')
                    ->live(),

                TextInput::make('password')
                    ->label('New password')
                    ->visible(fn (Get $get): bool => (bool) $get('set_password'))
                    ->required(fn (Get $get): bool => (bool) $get('set_password'))
                    ->minLength(8)
                    ->maxLength(255)
                    ->copyable(),
            ])
            ->action(function (array $data): void {
                abort_unless($this->canSendWelcome(), 403);

                $notifier = app(NewUserNotifier::class);

                if (! $notifier->isEnabled()) {
                    Notification::make()
                        ->warning()
                        ->title('The welcome email is switched off')
                        ->body('Turn it on in Users → User settings first.')
                        ->send();

                    return;
                }

                $user = $this->user();
                $password = ($data['set_password'] ?? false) ? (string) $data['password'] : null;

                if ($password !== null) {
                    $user->update(['password' => $password]);
                }

                $notifier->send($user, $password, copies: false);

                Notification::make()
                    ->success()
                    ->title('Welcome email on its way to '.$user->email)
                    ->body($password !== null ? 'Their password was changed to the one in the email.' : null)
                    ->send();
            });
    }

    private function canSendWelcome(): bool
    {
        $user = $this->user();

        return $user->last_login_at === null
            && (bool) auth()->user()?->can('update', $user);
    }

    private function user(): User
    {
        /** @var User */
        return $this->getRecord();
    }
}
