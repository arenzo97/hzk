<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Models\Person;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Portal\PortalTime;
use Illuminate\Support\Carbon;

/** Manager-facing numbers over draft assignments on future dates, in a fixed number of queries. */
class RotaStats
{
    /**
     * @return array{
     *     perMember: list<array{person: Person, count: int, doubleRoleDates: list<Carbon>}>,
     *     unfilled: list<array{date: Carbon, label: ?string, roles: list<string>}>,
     *     unavailableAssigned: list<array{person: Person, date: Carbon, role: ?string}>,
     *     unused: list<Person>,
     *     availability: array{answered: int, notAnswered: int},
     *     mode: AvailabilityMode,
     *     unavailableByDate: array<int, int>,
     *     unavailableByPerson: array<int, int>,
     * }
     */
    public function for(Rota $rota): array
    {
        $today = PortalTime::today()->format('Y-m-d');
        $members = $rota->section->members()->get()->sortBy(fn (Person $p) => mb_strtolower($p->name))->keyBy('id');
        $dates = $rota->dates()->from($today)->get()->keyBy('id');
        $roles = $rota->roles()->get(['id', 'name'])->pluck('name', 'id');
        $status = app(RotaBuilder::class)->dateStatus($rota);

        $assignments = RotaAssignment::query()->whereIn('rota_date_id', $dates->keys())->get();
        $answers = RotaAvailability::query()->whereIn('rota_date_id', $dates->keys())->get();

        $byPerson = $assignments->groupBy('person_id');

        $perMember = $members->map(function (Person $person) use ($byPerson, $dates) {
            $mine = $byPerson->get($person->id, collect());
            $double = $mine->groupBy('rota_date_id')->filter(fn ($rows) => $rows->count() > 1)->keys()
                ->map(fn ($id) => $dates[$id]->date)->sort()->values()->all();

            return ['person' => $person, 'count' => $mine->count(), 'doubleRoleDates' => $double];
        })->values()->sortBy([['count', 'desc'], fn ($a, $b) => strcasecmp($a['person']->name, $b['person']->name)])->values()->all();

        $unfilled = [];
        foreach ($dates as $date) {
            if (($status[$date->id] ?? 'empty') === 'complete') {
                continue;
            }
            $covered = $assignments->where('rota_date_id', $date->id)->pluck('rota_role_id')->filter()->all();
            $missing = $roles->isEmpty() ? ['People'] : $roles->reject(fn ($name, $id) => in_array($id, $covered, true))->values()->all();
            if ($missing !== []) {
                $unfilled[] = ['date' => $date->date, 'label' => $date->label, 'roles' => $missing];
            }
        }

        $unavailable = $answers->where('status', AvailabilityStatus::Unavailable)
            ->map(fn ($a) => $a->person_id.'|'.$a->rota_date_id)->flip();
        $unavailableAssigned = $assignments
            ->filter(fn ($a) => $unavailable->has($a->person_id.'|'.$a->rota_date_id) && $members->has($a->person_id))
            ->sortBy(fn ($a) => $dates[$a->rota_date_id]->date->format('Y-m-d').'|'.mb_strtolower($members[$a->person_id]->name))
            ->map(fn ($a) => [
                'person' => $members[$a->person_id],
                'date' => $dates[$a->rota_date_id]->date,
                'role' => $a->rota_role_id ? ($roles[$a->rota_role_id] ?? null) : null,
            ])->values()->all();

        $answeredIds = $answers->pluck('person_id')->unique();
        $answered = $members->keys()->filter(fn ($id) => $answeredIds->contains($id))->count();

        $unavailableByDate = $dates->map(fn ($d) => $answers->where('rota_date_id', $d->id)->where('status', AvailabilityStatus::Unavailable)->filter(fn ($a) => $members->has($a->person_id))->count())->all();
        $unavailableByPerson = $members->map(fn (Person $p) => $answers->where('person_id', $p->id)->where('status', AvailabilityStatus::Unavailable)->count())->all();

        return [
            'perMember' => $perMember,
            'unfilled' => $unfilled,
            'unavailableAssigned' => $unavailableAssigned,
            'unused' => $members->filter(fn (Person $p) => ! $byPerson->has($p->id))->values()->all(),
            'availability' => ['answered' => $answered, 'notAnswered' => $members->count() - $answered],
            'mode' => $rota->availability_mode,
            'unavailableByDate' => $unavailableByDate,
            'unavailableByPerson' => $unavailableByPerson,
        ];
    }
}
