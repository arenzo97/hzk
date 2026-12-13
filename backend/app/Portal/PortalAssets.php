<?php

namespace App\Portal;

class PortalAssets
{
    public static function css(): string
    {
        $url = asset('css/portal.css');
        $path = public_path('css/portal.css');

        return is_file($path) ? $url.'?v='.filemtime($path) : $url;
    }
}
