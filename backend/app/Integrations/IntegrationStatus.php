<?php

namespace App\Integrations;

use App\Integrations\Contracts\SignInIntegration;
use App\Models\Integration;

enum IntegrationStatus: string
{
    case NotSetUp = 'Not set up';
    case Off = 'Off';
    case On = 'On';

    public static function for(Integration $integration, SignInIntegration $definition): self
    {
        if (! $definition->isSetUp($integration)) {
            return self::NotSetUp;
        }

        return $integration->enabled ? self::On : self::Off;
    }
}
