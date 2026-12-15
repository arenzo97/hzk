<?php

namespace App\Enums;

enum AvailabilityMode: string
{
    case AvailableUnavailable = 'available_unavailable';
    case UnavailableOnly = 'unavailable_only';

    public function label(): string
    {
        return match ($this) {
            self::AvailableUnavailable => 'Available or unavailable',
            self::UnavailableOnly => 'Unavailable only (Not set means available)',
        };
    }
}
