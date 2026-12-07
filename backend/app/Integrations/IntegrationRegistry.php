<?php

namespace App\Integrations;

use App\Integrations\Contracts\MailIntegration;
use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\Mail\MailConfig;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;

class IntegrationRegistry
{
    /** @return array<string, SignInIntegration> */
    public function signIn(): array
    {
        return array_filter($this->all(), fn (object $integration): bool => $integration instanceof SignInIntegration);
    }

    /** @return array<string, MailIntegration> */
    public function mail(): array
    {
        return array_filter($this->all(), fn (object $integration): bool => $integration instanceof MailIntegration);
    }

    /**
     * The sign-in integrations that are enabled and set up, i.e. shown on the login page.
     *
     * @return array<string, SignInIntegration>
     */
    public function usableSignIn(): array
    {
        return array_filter($this->signIn(), fn (SignInIntegration $integration): bool => $this->usable($integration->key()));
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

    public function mailFor(string $key): ?MailIntegration
    {
        return $this->mail()[$key] ?? null;
    }

    /** The first mail integration, in registry order, that is set up and switched on. */
    public function usableMailConfig(): ?MailConfig
    {
        foreach ($this->mail() as $key => $definition) {
            $config = $definition->mailConfig(Integration::for($key));

            if ($config !== null) {
                return $config;
            }
        }

        return null;
    }

    /** @return array<string, SignInIntegration|MailIntegration> */
    private function all(): array
    {
        $microsoft = new MicrosoftIntegration;

        return [$microsoft->key() => $microsoft];
    }
}
