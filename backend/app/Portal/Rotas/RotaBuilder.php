<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityStatus;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Tags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Roles and assignments for a rota. Only section members can be assigned; past dates are read-only. */
class RotaBuilder
{
    /** @param  array{name: string, description?: ?string, roles?: array<int, array{name: string, tags?: array<int, mixed>}>}  $data */
    public function createRota(PortalSection $section, array $data): Rota
    {
        return DB::transaction(function () use ($section, $data): Rota {
            $rota = $section->rotas()->create([
                'name' => trim($data['name']),
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
            ]);

            foreach ($data['roles'] ?? [] as $role) {
                $this->addRole($rota, $role['name'], $role['tags'] ?? []);
            }

            return $rota;
        });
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

    /** Returns the existing row when the (date, user, role) assignment is already there, including a concurrent insert. */
    public function assign(RotaDate $date, User $user, ?RotaRole $role): RotaAssignment
    {
        $rota = $date->rota;

        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        if ($role !== null && $role->rota_id !== $rota->getKey()) {
            throw new InvalidArgumentException('That role belongs to another rota.');
        }

        if (! $rota->section->members()->whereKey($user->getKey())->exists()) {
            throw new InvalidArgumentException('Only members of the section can be assigned.');
        }

        $existing = fn (): ?RotaAssignment => $this->query($date, $user, $role)->first();

        if ($found = $existing()) {
            return $found;
        }

        try {
            return DB::transaction(fn () => RotaAssignment::query()->create([
                'rota_date_id' => $date->getKey(),
                'user_id' => $user->getKey(),
                'rota_role_id' => $role?->getKey(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $existing() ?? throw new InvalidArgumentException('Could not save that assignment.');
        }
    }

    public function unassign(RotaDate $date, User $user, ?RotaRole $role): void
    {
        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }

        $this->query($date, $user, $role)->delete();
    }

    /**
     * Section members only, best first: more shared tags, then Available before unanswered before Unavailable, then name.
     *
     * @return Collection<int, array{user: User, tags: array<int, string>, matches: int, availability: ?AvailabilityStatus}>
     */
    public function candidates(Rota $rota, RotaDate $date, ?RotaRole $role): Collection
    {
        $wanted = $role?->suggested_tags ?? [];
        $answers = RotaAvailability::query()->where('rota_date_id', $date->getKey())->pluck('status', 'user_id');

        return $rota->section->members()->get()
            ->map(function (User $user) use ($wanted, $answers): array {
                $tags = array_values($user->pivot?->tags ?? []);

                return [
                    'user' => $user,
                    'tags' => $tags,
                    'matches' => count(array_intersect($wanted, $tags)),
                    'availability' => $answers->get($user->getKey()),
                ];
            })
            ->sort(fn (array $a, array $b): int => [-$a['matches'], $this->rank($a['availability']), mb_strtolower($a['user']->name), $a['user']->getKey()]
                <=> [-$b['matches'], $this->rank($b['availability']), mb_strtolower($b['user']->name), $b['user']->getKey()])
            ->values();
    }

    public function hasRolelessAssignments(Rota $rota): bool
    {
        return $rota->assignments()->whereNull('rota_role_id')->exists();
    }

    private function rank(?AvailabilityStatus $status): int
    {
        return match ($status) {
            AvailabilityStatus::Available => 0,
            null => 1,
            AvailabilityStatus::Unavailable => 2,
        };
    }

    /** @return Builder<RotaAssignment> */
    private function query(RotaDate $date, User $user, ?RotaRole $role)
    {
        return RotaAssignment::query()
            ->where('rota_date_id', $date->getKey())
            ->where('user_id', $user->getKey())
            ->when($role === null, fn ($q) => $q->whereNull('rota_role_id'), fn ($q) => $q->where('rota_role_id', $role->getKey()));
    }
}
