<?php

namespace App\Integrations\Facebook;

use App\Integrations\IntegrationStatus;
use App\Models\Integration;

final class FacebookIntegration
{
    public const KEY = 'facebook';

    public function label(): string
    {
        return 'Facebook';
    }

    public function description(): string
    {
        return 'Show posts from your Facebook Pages on the website.';
    }

    public function logo(): string
    {
        return '/images/integrations/facebook.svg';
    }

    public function icon(): string
    {
        return 'heroicon-o-newspaper';
    }

    public function stored(): Integration
    {
        return Integration::for(self::KEY);
    }

    public function appIsSetUp(Integration $integration): bool
    {
        $credentials = $integration->safeCredentials();

        return filled($integration->settings['app_id'] ?? null)
            && filled($integration->settings['config_id'] ?? null)
            && filled($credentials['app_secret'] ?? null);
    }

    public function isConnected(Integration $integration): bool
    {
        return $this->appIsSetUp($integration)
            && filled($integration->safeCredentials()['business_token'] ?? null);
    }

    public function status(Integration $integration): IntegrationStatus
    {
        if (! $this->isConnected($integration)) {
            return IntegrationStatus::NotSetUp;
        }

        return $integration->enabled ? IntegrationStatus::On : IntegrationStatus::Off;
    }

    public function isOn(): bool
    {
        return $this->status($this->stored()) === IntegrationStatus::On;
    }
}
