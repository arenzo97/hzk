<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\Rota;
use App\Portal\PortalTime;
use Carbon\CarbonInterface;

/**
 * One line describing a rota's dates. Uses the loaded `dates` relation, so eager-load it for lists.
 * Years are shown on every date when any date falls outside the current year.
 */
class RotaSummary
{
    public static function for(Rota $rota): string
    {
        $dates = $rota->dates->pluck('date')->sort()->values();

        if ($dates->isEmpty()) {
            return 'No dates yet';
        }

        $currentYear = PortalTime::today()->year;
        $withYear = $dates->contains(fn (CarbonInterface $d): bool => $d->year !== $currentYear);
        $format = fn (CarbonInterface $d): string => $d->format($withYear ? 'j M Y' : 'j M');

        if ($dates->count() === 1) {
            return $format($dates->first());
        }

        $range = $format($dates->first()).' – '.$format($dates->last());
        $weekday = $dates->first()->format('l');

        if ($dates->every(fn (CarbonInterface $d): bool => $d->format('l') === $weekday)) {
            $weekly = $dates->every(fn (CarbonInterface $d, int $i): bool => $i === 0
                || (int) $dates[$i - 1]->diffInDays($d) === 7);

            return ($weekly ? "Every {$weekday}" : "{$weekday}s").' · '.$range;
        }

        return $dates->count().' dates · '.$range;
    }
}
