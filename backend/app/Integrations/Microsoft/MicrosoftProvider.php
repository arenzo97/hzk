<?php

namespace App\Integrations\Microsoft;

use SocialiteProviders\Microsoft\Provider;

/**
 * Exposes the validated id_token tenant id (tid) on the user, so sign-in can verify
 * which directory the account belongs to.
 */
class MicrosoftProvider extends Provider
{
    public function user()
    {
        $user = parent::user();

        return $user->setRaw([...$user->getRaw(), 'tid' => $this->getClaims()?->tid]);
    }
}
