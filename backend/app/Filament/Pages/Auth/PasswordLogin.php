<?php

namespace App\Filament\Pages\Auth;

use App\Integrations\IntegrationRegistry;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\View\PanelsRenderHook;

/**
 * The email and password form at /login/password, for accounts without single sign-on and
 * as a way in when the identity provider is unavailable.
 */
class PasswordLogin extends BaseLogin
{
    public const ROUTE = 'auth.login.password';

    public static function url(): string
    {
        return Filament::getCurrentOrDefaultPanel()->route(self::ROUTE);
    }

    /**
     * Shares Login's bucket so the two forms together allow one set of attempts, not two.
     */
    protected function getRateLimitKey($method, $component = null)
    {
        return parent::getRateLimitKey($method, Login::class);
    }

    public function content(Schema $schema): Schema
    {
        // Leaves out PanelsRenderHook::AUTH_LOGIN_FORM_AFTER: the sign-in plugin renders its
        // buttons there unscoped, and they belong on /login only.
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getFormContentComponent(),
                $this->getMultiFactorChallengeFormContentComponent(),
                Actions::make([
                    Action::make('backToSingleSignOn')
                        ->label($this->backLinkLabel(...))
                        ->link()
                        ->url(Filament::getLoginUrl()),
                ])
                    ->alignment(Alignment::Center)
                    ->visible(fn (): bool => $this->backLinkLabel() !== null),
            ]);
    }

    protected function backLinkLabel(): ?string
    {
        $usable = app(IntegrationRegistry::class)->usableSignIn();

        return match (count($usable)) {
            0 => null,
            1 => 'Back to '.reset($usable)->label().' sign-in',
            default => 'Back to single sign-on',
        };
    }
}
