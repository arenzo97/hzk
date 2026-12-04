<?php

namespace App\Integrations;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;

class IntegrationRegistry
{
    /** @return array<string, SignInIntegration> */
    public function signIn(): array
    {
        $microsoft = new MicrosoftIntegration;

        return [$microsoft->key() => $microsoft];
    }

    public function usable(string $key): bool
    {
        $definition = $this->signInFor($key);

        if ($definition === null) {
            return false;
        }

        $integration = Integration::for($key);

        return $integration->enabled && $definition->isSetUp($integration);
    }

    public function signInFor(string $key): ?SignInIntegration
    {
        return $this->signIn()[$key] ?? null;
    }
}
