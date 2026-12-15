<?php

namespace App\Portal;

use Carbon\CarbonImmutable;

class PortalTime
{
    public static function timezone(): string
    {
        return config('portal.timezone') ?: config('app.timezone');
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }
}
