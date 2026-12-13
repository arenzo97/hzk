<?php

namespace App\Filament\Pages\Auth;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

/**
 * Our users have first_name/last_name instead of name, may have no password (SSO only),
 * and can link or unlink their sign-in accounts here.
 */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('first_name')
                    ->label('First name')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                TextInput::make('last_name')
                    ->label('Last name')
                    ->required()
                    ->maxLength(255),
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }

    /**
     * Users without a password (SSO only) can set one without being asked for a current one.
     */
    protected function getCurrentPasswordFormComponent(): Component
    {
        return parent::getCurrentPasswordFormComponent()
            ->visible(fn (Get $get): bool => $this->currentUser()->hasPassword()
                && (filled($get('password')) || ($get('email') !== $this->getUser()->getAttributeValue('email'))));
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
                ...Arr::wrap($this->getLinkedAccountsContentComponent()),
                ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
            ]);
    }

    protected function getLinkedAccountsContentComponent(): ?Component
    {
        // Account linking is an admin-host flow; on the portal the first Microsoft sign-in links automatically.
        if (Filament::getCurrentPanel()?->getId() !== 'admin') {
            return null;
        }

        $rows = [];

        foreach (app(IntegrationRegistry::class)->signIn() as $key => $integration) {
            if (app(IntegrationRegistry::class)->usable($key)) {
                $rows[] = $this->linkedAccountRow($key, $integration);
            }
        }

        if ($rows === []) {
            return null;
        }

        return Section::make('Linked accounts')
            ->compact()
            ->divided()
            ->schema($rows);
    }

    private function linkedAccountRow(string $key, SignInIntegration $integration): Component
    {
        $isLinked = fn (): bool => $this->currentUser()->socialiteUsers()->where('provider', $key)->exists();

        return Section::make($integration->label())
            ->key("linked-account-$key")
            ->compact()
            ->schema([
                Text::make(fn (): string => match (true) {
                    ! $isLinked() => 'Not linked.',
                    $this->currentUser()->hasPassword() => 'Linked.',
                    default => 'Linked. Set a password before you can unlink it.',
                }),
                Actions::make([
                    Action::make("link_$key")
                        ->label('Link')
                        ->url(route('filament.admin.integrations.link', ['provider' => $key]))
                        ->visible(fn (): bool => ! $isLinked()),
                    Action::make("unlink_$key")
                        ->label('Unlink')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (): bool => $isLinked() && $this->currentUser()->hasPassword())
                        ->action(function () use ($key, $integration): void {
                            $user = $this->currentUser();

                            if (! $user->hasPassword()) {
                                return;
                            }

                            $user->socialiteUsers()->where('provider', $key)->delete();

                            Notification::make()
                                ->title($integration->label().' account unlinked.')
                                ->success()
                                ->send();
                        }),
                ]),
            ]);
    }

    private function currentUser(): User
    {
        /** @var User */
        return $this->getUser();
    }
}
