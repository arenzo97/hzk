<?php

namespace App\Integrations\SignIn;

enum SignInDecision
{
    case Allowed;
    case Disabled;
    case IdentityRejected;
    case DomainRejected;

    public function isAllowed(): bool
    {
        return $this === self::Allowed;
    }
}
