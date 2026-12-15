<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The portal's authenticate middleware. A signed-in person the portal refuses (no sections,
 * or removed from their last one) is signed out and sent to the login page with an
 * explanation, instead of Filament's bare 403.
 */
class AuthenticatePortal extends Authenticate
{
    public const REFUSED_FLASH = 'portal.refused';

    public const REFUSED_MESSAGE = "You don't have access to any portal sections yet. Ask your group's Portal Admin to invite you.";

    protected function authenticate($request, array $guards): void
    {
        $guard = Filament::auth();
        $user = $guard->user();

        if ($user instanceof FilamentUser && ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->flash(self::REFUSED_FLASH, self::REFUSED_MESSAGE);

            throw new HttpResponseException(redirect(Filament::getLoginUrl()));
        }

        parent::authenticate($request, $guards);
    }
}
