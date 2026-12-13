<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\PortalSection;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\PortalTime;

class RotaCleanup
{
    /**
     * Drops a departed member's future (today or later) assignments, availability and
     * published snapshot rows in the section's rotas. Past rows stay as history. Sends nothing.
     */
    public function memberLeft(PortalSection $section, User $user): void
    {
        $today = PortalTime::today()->format('Y-m-d');
        $rotaIds = $section->rotas()->select('rotas.id');
        $futureDateIds = RotaDate::query()->select('id')
            ->whereIn('rota_id', $rotaIds)
            ->whereDate('date', '>=', $today);

        RotaAssignment::query()->where('user_id', $user->getKey())->whereIn('rota_date_id', $futureDateIds)->delete();
        RotaAvailability::query()->where('user_id', $user->getKey())->whereIn('rota_date_id', $futureDateIds)->delete();
        RotaPublishedAssignment::query()
            ->where('user_id', $user->getKey())
            ->whereIn('rota_id', $rotaIds)
            ->whereDate('date', '>=', $today)
            ->delete();
    }
}
