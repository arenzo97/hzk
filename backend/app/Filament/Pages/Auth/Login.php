<?php

namespace App\Filament\Pages\Auth;

use App\Integrations\IntegrationRegistry;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\View\PanelsRenderHook;

/**
 * Single sign-on first: when a sign-in integration is usable, /login shows only its button(s)
 * and a link to the password form (PasswordLogin). Otherwise it is Filament's password login.
 */
class Login extends BaseLogin
{
    /**
     * The form is hidden, not disabled, while single sign-on is usable: refuse the Livewire call
     * too. Password sign-in then goes through PasswordLogin.
     */
    public function authenticate(): ?LoginResponse
    {
        abort_if(app(IntegrationRegistry::class)->usableSignIn() !== [], 404);

        return parent::authenticate();
    }

    public function content(Schema $schema): Schema
    {
        if (app(IntegrationRegistry::class)->usableSignIn() === []) {
            return parent::content($schema);
        }

        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                // The sign-in plugin renders its buttons, and any refusal message, on this hook.
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
                Actions::make([
                    Action::make('tryAnotherWay')
                        ->label('Try another way')
                        ->link()
                        ->url(PasswordLogin::url()),
                ])->alignment(Alignment::Center),
            ]);
    }
}
