<?php

namespace App\Integrations;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\Microsoft\MicrosoftIntegration;

class IntegrationRegistry
{
    /** @return array<string, SignInIntegration> */
    public function signIn(): array
    {
        $microsoft = new MicrosoftIntegration;

        return [$microsoft->key() => $microsoft];
    }

    public function signInFor(string $key): ?SignInIntegration
    {
        return $this->signIn()[$key] ?? null;
    }
}
