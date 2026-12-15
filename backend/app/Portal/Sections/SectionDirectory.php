<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SectionDirectory
{
    /** @return Collection<int, PortalSection> */
    public function visibleTo(User $user): Collection
    {
        if ($user->can('viewAll', PortalSection::class) || $user->can('manageAllMembers', PortalSection::class)) {
            return PortalSection::query()->ordered()->get();
        }

        if ($user->person_id === null) {
            return new Collection;
        }

        return PortalSection::query()
            ->active()
            ->whereHas('members', fn ($query) => $query->whereKey($user->person_id))
            ->ordered()
            ->get();
    }

    /** Hidden sections answer 404, never 403, so their existence isn't revealed. */
    public function findForUser(User $user, string $slug): PortalSection
    {
        $section = PortalSection::query()->where('slug', $slug)->first();

        if ($section === null || $user->cannot('viewInPortal', $section)) {
            throw new NotFoundHttpException;
        }

        return $section;
    }

    /**
     * The Portal Admin role is membership-based: an active section's own admin may
     * manage its members. Managing every section (active or not) is the explicit
     * ManageAllMembers:PortalSection permission, which super_admin has via Shield.
     * ViewAll alone never grants it.
     */
    public function canManageMembers(User $user, PortalSection $section): bool
    {
        if ($user->can('ManageAllMembers:PortalSection')) {
            return true;
        }

        return $section->is_active && $user->portalRoleIn($section) === PortalRole::Admin;
    }

    /** ViewAll:PortalSection: read every section's rotas without managing them. */
    public function canViewAll(User $user): bool
    {
        return $user->can('ViewAll:PortalSection');
    }

    /** Same rule as managing members: a section's rotas are run by whoever runs its people. */
    public function canManageRotas(User $user, PortalSection $section): bool
    {
        return $this->canManageMembers($user, $section);
    }
}
