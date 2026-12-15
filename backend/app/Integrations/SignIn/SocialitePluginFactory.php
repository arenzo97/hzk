<?php

namespace App\Integrations\SignIn;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\IntegrationRegistry;
use App\Models\SocialiteUser;
use App\Models\User;
use DutchCodingCompany\FilamentSocialite\FilamentSocialitePlugin;
use DutchCodingCompany\FilamentSocialite\Provider;
use Laravel\Socialite\Contracts\User as OAuthUser;

/**
 * The single sign-in plugin shared by the admin and portal panels. Only the admin
 * may create accounts; the portal signs in people who already exist.
 */
class SocialitePluginFactory
{
    public static function make(bool $mayRegister): FilamentSocialitePlugin
    {
        $providers = array_map(
            fn (SignInIntegration $integration) => Provider::make($integration->key())
                ->label($integration->label())
                ->icon($integration->icon())
                ->scopes($integration->scopes())
                ->visible(fn (): bool => app(IntegrationRegistry::class)->usable($integration->key())),
            array_values(app(IntegrationRegistry::class)->signIn()),
        );

        $plugin = FilamentSocialitePlugin::make()
            ->slug('auth')
            // The buttons stand alone on the SSO-first login page, with no form above them.
            ->showDivider(false)
            ->providers($providers)
            ->socialiteUserModelClass(SocialiteUser::class)
            // A cancelled consent or refused token exchange returns to the login form instead of a 500.
            ->handleOauthClientErrors()
            ->authorizeUserUsing(fn (FilamentSocialitePlugin $plugin, OAuthUser $oauthUser) => app(SignInGate::class)
                ->check(request()->route('provider'), $oauthUser)
                ->isAllowed())
            ->resolveUserUsing(fn (string $provider, OAuthUser $oauthUser) => app(SignInAccounts::class)->resolve($provider, $oauthUser));

        if (! $mayRegister) {
            // Registration also gates linking a first sign-in to an existing user, so allow
            // exactly that and nothing else: an unknown email is refused, never created.
            return $plugin->registration(fn (string $provider, OAuthUser $oauthUser, ?User $user): bool => $user !== null);
        }

        return $plugin
            ->registration(fn (string $provider, OAuthUser $oauthUser, ?User $user) => app(SignInAccounts::class)->mayRegister($provider, $oauthUser, $user))
            ->createUserUsing(fn (string $provider, OAuthUser $oauthUser) => app(SignInAccounts::class)->create($provider, $oauthUser));
    }
}
