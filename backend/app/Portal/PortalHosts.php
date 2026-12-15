<?php

namespace App\Portal;

use Filament\Facades\Filament;

/**
 * The hosts the two Filament panels answer on, derived from configuration.
 */
class PortalHosts
{
    public static function admin(): string
    {
        return (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    public static function portal(): string
    {
        return (string) parse_url((string) config('portal.url'), PHP_URL_HOST);
    }

    /** The portal's home page, on the portal host whatever host the current request is on. */
    public static function homeUrl(): string
    {
        return Filament::getPanel('portal')->route('pages.dashboard');
    }
}
