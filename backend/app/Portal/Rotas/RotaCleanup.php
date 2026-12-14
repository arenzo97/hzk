<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\Person;
use App\Models\PortalSection;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Portal\PortalTime;

class RotaCleanup
{
    /**
     * Drops a departed member's future (today or later) assignments, availability and
     * published snapshot rows in the section's rotas. Past rows stay as history. Sends nothing.
     */
    public function memberLeft(PortalSection $section, Person $person): void
    {
        $today = PortalTime::today()->format('Y-m-d');
        $rotaIds = $section->rotas()->select('rotas.id');
        $futureDateIds = RotaDate::query()->select('id')
            ->whereIn('rota_id', $rotaIds)
            ->whereDate('date', '>=', $today);

        RotaAssignment::query()->where('person_id', $person->getKey())->whereIn('rota_date_id', $futureDateIds)->delete();
        RotaAvailability::query()->where('person_id', $person->getKey())->whereIn('rota_date_id', $futureDateIds)->delete();
        RotaPublishedAssignment::query()
            ->where('person_id', $person->getKey())
            ->whereIn('rota_id', $rotaIds)
            ->whereDate('date', '>=', $today)
            ->delete();
    }
}
