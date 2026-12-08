<?php

namespace App\Integrations\SignIn;

use App\Models\Integration;
use App\Models\User;
use App\Notifications\NewUserNotifier;
use App\Support\RoleCapabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as OAuthUser;

/**
 * Finds, links and creates the panel user behind an allowed external sign-in.
 */
class SignInAccounts
{
    /** The one user whose email matches case-insensitively; null when none or ambiguous. */
    public function resolve(string $provider, OAuthUser $oauthUser): ?User
    {
        if (blank($oauthUser->getEmail())) {
            return null;
        }

        $matches = $this->matchingEmail($oauthUser->getEmail())->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function mayRegister(string $provider, OAuthUser $oauthUser, ?User $user): bool
    {
        if ($user !== null) {
            return true;
        }

        // An ambiguous match never auto-registers: it would collide with the existing accounts.
        if (blank($oauthUser->getEmail()) || $this->matchingEmail($oauthUser->getEmail())->exists()) {
            return false;
        }

        $settings = $this->settings($provider);
        $role = $settings->defaultRole();

        if (! $settings->autoRegister || $role === null) {
            return false;
        }

        // The settings page requires domains for an editing default role, but the role can gain
        // permissions after saving: never auto-register editors without a domain filter.
        if ($settings->domains === [] && RoleCapabilities::canEdit($role)) {
            $tid = $oauthUser->getRaw()['tid'] ?? null;

            Log::warning('sign-in refused', [
                'provider' => $provider,
                'tid' => is_scalar($tid) ? $tid : null,
                'oid' => $oauthUser->getId(),
                'reason' => 'UnsafeAutoRegister',
            ]);

            return false;
        }

        return true;
    }

    public function create(string $provider, OAuthUser $oauthUser): User
    {
        $raw = $oauthUser->getRaw();
        $name = trim((string) $oauthUser->getName());

        $user = User::forceCreate([
            'first_name' => $this->rawString($raw, 'givenName') ?? Str::before($name, ' '),
            'last_name' => $this->rawString($raw, 'surname') ?? trim(Str::contains($name, ' ') ? Str::after($name, ' ') : ''),
            'email' => strtolower($oauthUser->getEmail()),
            'password' => null,
            'email_verified_at' => now(),
        ]);

        $user->assignRole($this->settings($provider)->defaultRole());

        // Queued: a mail problem never holds up or breaks the sign-in. No password to include.
        app(NewUserNotifier::class)->send($user, null);

        return $user;
    }

    private function matchingEmail(string $email): Builder
    {
        return User::query()->whereRaw('lower(email) = ?', [strtolower($email)]);
    }

    private function settings(string $provider): SignInSettings
    {
        return SignInSettings::fromIntegration(Integration::for($provider));
    }

    /** @param array<string, mixed> $raw */
    private function rawString(array $raw, string $key): ?string
    {
        $value = $raw[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
