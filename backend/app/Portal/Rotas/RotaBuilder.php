<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability as AvailabilityService;
use App\Portal\Tags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Roles and assignments for a rota. Only section members can be assigned; past dates are read-only. */
class RotaBuilder
{
    /** @param  array{name: string, description?: ?string, copy_roles_from?: int|string|null, roles?: array<int, array{name: string, tags?: array<int, mixed>}>}  $data */
    public function createRota(PortalSection $section, array $data): Rota
    {
        $source = filled($data['copy_roles_from'] ?? null)
            ? $section->rotas()->find($data['copy_roles_from'])
                ?? throw new InvalidArgumentException('Roles can only be copied from a rota in the same section.')
            : null;

        return DB::transaction(function () use ($section, $data, $source): Rota {
            $rota = $section->rotas()->create([
                'name' => trim($data['name']),
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                'availability_mode' => AvailabilityMode::tryFrom((string) ($data['availability_mode'] ?? '')) ?? AvailabilityMode::AvailableUnavailable,
            ]);

            $names = [];

            foreach ($source?->roles ?? [] as $role) {
                $names[mb_strtolower($role->name)] = true;
                $this->addRole($rota, $role->name, $role->suggested_tags ?? []);
            }

            foreach ($data['roles'] ?? [] as $role) {
                if (isset($names[mb_strtolower(trim($role['name']))])) {
                    continue;
                }

                $this->addRole($rota, $role['name'], $role['tags'] ?? []);
            }

            return $rota;
        });
    }

    /** Renames and re-describes a rota. Nobody is notified. */
    public function updateDetails(Rota $rota, string $name, ?string $description): void
    {
        $name = trim($name);
        $description = filled($description) ? trim((string) $description) : null;

        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('A rota needs a name of up to 120 characters.');
        }

        if ($description !== null && mb_strlen($description) > 1000) {
            throw new InvalidArgumentException('The description can be up to 1000 characters.');
        }

        $rota->update(['name' => $name, 'description' => $description]);
    }

    /** @param  array<int, mixed>  $suggestedTags */
    public function addRole(Rota $rota, string $name, array $suggestedTags): RotaRole
    {
        return $rota->roles()->create([
            'name' => trim($name),
            'suggested_tags' => Tags::normalise($suggestedTags),
            'sort' => ((int) $rota->roles()->max('sort')) + 1,
        ]);
    }

    /** @param  array<int, mixed>  $suggestedTags */
    public function updateRole(RotaRole $role, string $name, array $suggestedTags): void
    {
        $role->update(['name' => trim($name), 'suggested_tags' => Tags::normalise($suggestedTags)]);
    }

    /** @param  list<int>  $roleIds */
    public function reorderRoles(Rota $rota, array $roleIds): void
    {
        DB::transaction(function () use ($rota, $roleIds): void {
            foreach (array_values($roleIds) as $position => $id) {
                $rota->roles()->whereKey($id)->update(['sort' => $position + 1]);
            }
        });
    }

    public function removeRole(RotaRole $role): void
    {
        $role->delete();
    }

    /** Returns the existing row when the (date, person, role) assignment is already there, including a concurrent insert. */
    public function assign(RotaDate $date, Person $person, ?RotaRole $role): RotaAssignment
    {
        $rota = $date->rota;

        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        if ($role !== null && $role->rota_id !== $rota->getKey()) {
            throw new InvalidArgumentException('That role belongs to another rota.');
        }

        if (! $rota->section->members()->whereKey($person->getKey())->exists()) {
            throw new InvalidArgumentException('Only members of the section can be assigned.');
        }

        $existing = fn (): ?RotaAssignment => $this->query($date, $person, $role)->first();

        if ($found = $existing()) {
            return $found;
        }

        try {
            return DB::transaction(fn () => RotaAssignment::query()->create([
                'rota_date_id' => $date->getKey(),
                'person_id' => $person->getKey(),
                'rota_role_id' => $role?->getKey(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $existing() ?? throw new InvalidArgumentException('Could not save that assignment.');
        }
    }

    /** Blank clears the note; at most 80 characters. */
    public function setNote(RotaAssignment $assignment, ?string $note): void
    {
        $note = trim((string) $note);

        if (mb_strlen($note) > 80) {
            throw new InvalidArgumentException('A note can be at most 80 characters.');
        }

        if ($assignment->date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        $assignment->update(['note' => $note === '' ? null : $note]);
    }

    public function unassign(RotaDate $date, Person $person, ?RotaRole $role): void
    {
        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        $this->query($date, $person, $role)->delete();
    }

    /**
     * Section members only. "Suggested" shares at least one tag with the role's suggested tags; both groups are
     * alphabetical, with no ranking by matches or availability. Without suggested tags everyone is in "others".
     * Availability is the effective answer: null is Not set (in unavailable-only mode that means available).
     *
     * @return array{suggested: Collection<int, array{person: Person, tags: array<int, string>, availability: ?AvailabilityStatus, viaPublicLink: bool}>, others: Collection<int, array{person: Person, tags: array<int, string>, availability: ?AvailabilityStatus, viaPublicLink: bool}>}
     */
    public function candidateGroups(Rota $rota, RotaDate $date, ?RotaRole $role): array
    {
        $wanted = $role?->suggested_tags ?? [];
        $answers = RotaAvailability::query()->where('rota_date_id', $date->getKey())->get()->keyBy('person_id');

        $rows = $rota->section->members()->get()
            ->map(fn (Person $person): array => [
                'person' => $person,
                'tags' => array_values($person->pivot?->tags ?? []),
                'availability' => app(AvailabilityService::class)->effective($rota, $answers->get($person->getKey())?->status),
                'viaPublicLink' => $answers->get($person->getKey())?->source === AvailabilityService::SOURCE_PUBLIC_LINK,
            ])
            ->sort(fn (array $a, array $b): int => [mb_strtolower($a['person']->name), $a['person']->getKey()]
                <=> [mb_strtolower($b['person']->name), $b['person']->getKey()])
            ->values();

        [$suggested, $others] = $rows->partition(fn (array $row): bool => array_intersect($wanted, $row['tags']) !== []);

        return ['suggested' => $suggested->values(), 'others' => $others->values()];
    }

    public function setComplete(RotaDate $date, bool $complete): void
    {
        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        $date->update(['completed_at' => $complete ? now() : null]);
    }

    /**
     * Complete when marked so, or every role has someone (no roles: anyone); partial with some assignment; else empty.
     * Two queries for the whole rota, however many dates.
     *
     * @return array<int, 'complete'|'partial'|'empty'>
     */
    public function dateStatus(Rota $rota): array
    {
        $roleIds = $rota->roles()->pluck('id')->all();
        $dates = $rota->dates()->without('entry')->get(['rota_dates.id', 'rota_dates.completed_at']);
        $filled = RotaAssignment::query()
            ->whereIn('rota_date_id', $dates->pluck('id'))
            ->get(['rota_date_id', 'rota_role_id'])
            ->groupBy('rota_date_id')
            ->map(fn (Collection $rows) => $rows->pluck('rota_role_id')->filter()->unique()->all());

        $status = [];

        foreach ($dates as $date) {
            $covered = $filled->get($date->id);
            $any = $covered !== null;

            $status[$date->id] = match (true) {
                $date->completed_at !== null => 'complete',
                ! $any => 'empty',
                $roleIds === [] => 'complete',
                array_diff($roleIds, $covered) === [] => 'complete',
                default => 'partial',
            };
        }

        return $status;
    }

    public function hasRolelessAssignments(Rota $rota): bool
    {
        return $rota->assignments()->whereNull('rota_role_id')->exists();
    }

    /** @return Builder<RotaAssignment> */
    private function query(RotaDate $date, Person $person, ?RotaRole $role)
    {
        return RotaAssignment::query()
            ->where('rota_date_id', $date->getKey())
            ->where('person_id', $person->getKey())
            ->when($role === null, fn ($q) => $q->whereNull('rota_role_id'), fn ($q) => $q->where('rota_role_id', $role->getKey()));
    }
}
