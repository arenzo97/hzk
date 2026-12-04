<?php

namespace App\Http\Controllers\Integrations;

use App\Filament\Pages\Auth\EditProfile;
use App\Http\Controllers\Controller;
use App\Integrations\IntegrationRegistry;
use App\Integrations\SignIn\SignInGate;
use App\Models\SocialiteUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\RedirectResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

/**
 * Links a sign-in provider account to the user who is already signed in, from the profile page.
 * The sign-in plugin's own callback can't be used for this: it would log in as the account's owner.
 */
class LinkAccountController extends Controller
{
    public function __construct(
        private IntegrationRegistry $registry,
        private SignInGate $gate,
    ) {}

    public function redirect(string $provider): SymfonyRedirectResponse
    {
        $integration = $this->registry->signInFor($provider) ?? abort(404);

        return $this->driver($provider)
            ->scopes($integration->scopes())
            ->redirect();
    }

    public function callback(string $provider): RedirectResponse
    {
        $this->registry->signInFor($provider) ?? abort(404);

        // The user cancelled, or the provider refused before issuing a code.
        if (filled(request()->query('error'))) {
            return $this->failed();
        }

        try {
            $oauthUser = $this->driver($provider)->user();
        } catch (InvalidStateException) {
            // Reloaded or bookmarked callback, expired session, forged URL or a bad id_token.
            return $this->failed();
        } catch (ClientException|RequestException $e) {
            // The provider refused the token exchange. Server errors still surface.
            if (! $this->isClientError($e)) {
                throw $e;
            }

            return $this->failed();
        }

        $user = Filament::auth()->user();

        if (! $this->gate->check($provider, $oauthUser)->isAllowed()) {
            return $this->back('That Microsoft account can’t be linked here.', 'danger');
        }

        $existing = SocialiteUser::findForProvider($provider, $oauthUser);

        if ($existing && (string) $existing->user_id !== (string) $user->getAuthIdentifier()) {
            return $this->back('That Microsoft account is already linked to another user.', 'danger');
        }

        if ($existing) {
            return $this->back('That Microsoft account is already linked to you.', 'info');
        }

        SocialiteUser::createForProvider($provider, $oauthUser, $user);

        return $this->back('Microsoft account linked.', 'success');
    }

    private function driver(string $provider): Provider
    {
        return Socialite::driver($provider)
            ->redirectUrl(route('filament.admin.integrations.link.callback', ['provider' => $provider]));
    }

    private function failed(): RedirectResponse
    {
        return $this->back('Couldn’t link that Microsoft account. Please try again.', 'danger');
    }

    private function isClientError(RequestException $e): bool
    {
        $status = $e->getResponse()?->getStatusCode();

        return $status !== null && $status >= 400 && $status < 500;
    }

    private function back(string $title, string $status): RedirectResponse
    {
        Notification::make()->title($title)->status($status)->send();

        return redirect()->to(EditProfile::getUrl());
    }
}
