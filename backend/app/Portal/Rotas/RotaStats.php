<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityStatus;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\User;
use App\Portal\PortalTime;
use Illuminate\Support\Carbon;

/** Manager-facing numbers over draft assignments on future dates, in a fixed number of queries. */
class RotaStats
{
    /**
     * @return array{
     *     perMember: list<array{user: User, count: int, doubleRoleDates: list<Carbon>}>,
     *     unfilled: list<array{date: Carbon, label: ?string, roles: list<string>}>,
     *     unavailableAssigned: list<array{user: User, date: Carbon, role: ?string}>,
     *     unused: list<User>,
     *     availability: array{answered: int, notAnswered: int},
     * }
     */
    public function for(Rota $rota): array
    {
        $today = PortalTime::today()->format('Y-m-d');
        $members = $rota->section->memberUsers()->get()->sortBy(fn ($u) => mb_strtolower($u->name))->keyBy('id');
        $dates = $rota->dates()->whereDate('date', '>=', $today)->orderBy('date')->get()->keyBy('id');
        $roles = $rota->roles()->get(['id', 'name'])->pluck('name', 'id');
        $status = app(RotaBuilder::class)->dateStatus($rota);

        $assignments = RotaAssignment::query()->whereIn('rota_date_id', $dates->keys())->get();
        $answers = RotaAvailability::query()->whereIn('rota_date_id', $dates->keys())->get();

        $byUser = $assignments->groupBy('user_id');

        $perMember = $members->map(function ($user) use ($byUser, $dates) {
            $mine = $byUser->get($user->id, collect());
            $double = $mine->groupBy('rota_date_id')->filter(fn ($rows) => $rows->count() > 1)->keys()
                ->map(fn ($id) => $dates[$id]->date)->sort()->values()->all();

            return ['user' => $user, 'count' => $mine->count(), 'doubleRoleDates' => $double];
        })->values()->sortBy([['count', 'desc'], fn ($a, $b) => strcasecmp($a['user']->name, $b['user']->name)])->values()->all();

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
            ->map(fn ($a) => $a->user_id.'|'.$a->rota_date_id)->flip();
        $unavailableAssigned = $assignments
            ->filter(fn ($a) => $unavailable->has($a->user_id.'|'.$a->rota_date_id) && $members->has($a->user_id))
            ->sortBy(fn ($a) => $dates[$a->rota_date_id]->date->format('Y-m-d').'|'.mb_strtolower($members[$a->user_id]->name))
            ->map(fn ($a) => [
                'user' => $members[$a->user_id],
                'date' => $dates[$a->rota_date_id]->date,
                'role' => $a->rota_role_id ? ($roles[$a->rota_role_id] ?? null) : null,
            ])->values()->all();

        $answeredIds = $answers->pluck('user_id')->unique();
        $answered = $members->keys()->filter(fn ($id) => $answeredIds->contains($id))->count();

        return [
            'perMember' => $perMember,
            'unfilled' => $unfilled,
            'unavailableAssigned' => $unavailableAssigned,
            'unused' => $members->filter(fn ($u) => ! $byUser->has($u->id))->values()->all(),
            'availability' => ['answered' => $answered, 'notAnswered' => $members->count() - $answered],
        ];
    }
}
