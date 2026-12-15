<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as Answer;
use App\Portal\PortalTime;

/**
 * One status line per wizard step, over upcoming dates only. Informational: steps are never gated.
 * Callers decide who may see it; it reads but never changes anything.
 */
class RotaProgress
{
    /** @return array<string, array{status: string, done: bool}> keyed calendar | availability | build | publish */
    public function for(Rota $rota): array
    {
        $dateIds = $rota->dates()->from(PortalTime::today()->format('Y-m-d'))->pluck('rota_dates.id');

        return [
            'calendar' => [
                'status' => $dateIds->isEmpty() ? 'No dates yet' : $dateIds->count().' '.str('date')->plural($dateIds->count()),
                'done' => $dateIds->isNotEmpty(),
            ],
            'availability' => [
                'status' => $this->availability($rota, $dateIds->all()),
                'done' => $rota->availability_requested_at !== null,
            ],
            'build' => $this->build($rota, $dateIds->all()),
            'publish' => [
                'status' => match (true) {
                    ! $rota->isPublished() => 'Draft',
                    app(RotaPublisher::class)->pendingChanges($rota)->isEmpty() => 'Published',
                    default => 'Changes waiting',
                },
                'done' => $rota->isPublished(),
            ],
        ];
    }

    /** @param list<int> $dateIds */
    private function availability(Rota $rota, array $dateIds): string
    {
        if (! $rota->availability_open) {
            return $rota->availability_requested_at === null ? 'Not started' : 'Closed';
        }

        $memberIds = $rota->section->members()->pluck('people.id');
        $answers = Answer::query()->whereIn('rota_date_id', $dateIds)->whereIn('person_id', $memberIds)->get(['person_id', 'status']);

        if ($rota->availability_mode === AvailabilityMode::UnavailableOnly) {
            $count = $answers->where('status', AvailabilityStatus::Unavailable)->pluck('person_id')->unique()->count();

            return 'Collecting · '.$count.' marked unavailable';
        }

        return 'Collecting · '.$answers->pluck('person_id')->unique()->count().' of '.$memberIds->count().' answered';
    }

    /**
     * Filled cells over upcoming roles x dates; on a role-less rota, dates with anyone on them.
     *
     * @param  list<int>  $dateIds
     * @return array{status: string, done: bool}
     */
    private function build(Rota $rota, array $dateIds): array
    {
        $roleIds = $rota->roles()->pluck('id');
        $assignments = RotaAssignment::query()->whereIn('rota_date_id', $dateIds)->get(['rota_date_id', 'rota_role_id']);

        if ($roleIds->isEmpty()) {
            $filled = $assignments->pluck('rota_date_id')->unique()->count();
            $total = count($dateIds);
        } else {
            $filled = $assignments->filter(fn (RotaAssignment $a) => $roleIds->contains($a->rota_role_id))
                ->map(fn (RotaAssignment $a) => $a->rota_date_id.'|'.$a->rota_role_id)->unique()->count();
            $total = count($dateIds) * $roleIds->count();
        }

        return ['status' => $filled.' of '.$total.' filled', 'done' => $filled > 0];
    }
}
