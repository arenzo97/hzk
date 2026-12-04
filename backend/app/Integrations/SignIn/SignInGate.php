<?php

namespace App\Integrations\SignIn;

use App\Integrations\IntegrationRegistry;
use App\Models\Integration;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User;

class SignInGate
{
    public function __construct(private IntegrationRegistry $registry) {}

    public function check(string $key, User $user): SignInDecision
    {
        $provider = $this->registry->signInFor($key);
        $integration = $provider ? Integration::for($key) : null;

        $decision = match (true) {
            ! $provider || ! $integration->enabled => SignInDecision::Disabled,
            ! $provider->passesIdentityCheck($integration, $user) => SignInDecision::IdentityRejected,
            ! SignInSettings::fromIntegration($integration)->allowsEmail($user->getEmail()) => SignInDecision::DomainRejected,
            default => SignInDecision::Allowed,
        };

        if (! $decision->isAllowed()) {
            $tid = $user->getRaw()['tid'] ?? null;

            Log::warning('sign-in refused', [
                'provider' => $key,
                'tid' => is_scalar($tid) ? $tid : null,
                'oid' => $user->getId(),
                'reason' => $decision->name,
            ]);
        }

        return $decision;
    }
}
