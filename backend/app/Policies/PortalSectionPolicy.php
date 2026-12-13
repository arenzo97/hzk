<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Admin-side abilities use Shield permissions (ViewAny:PortalSection, ...).
 * Portal-side abilities depend on membership: ViewAll:PortalSection lets someone
 * see every section, but never manage its members.
 */
class PortalSectionPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:PortalSection');
    }

    public function view(User $user, PortalSection $section): bool
    {
        return $user->can('View:PortalSection');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:PortalSection');
    }

    public function update(User $user, PortalSection $section): bool
    {
        return $user->can('Update:PortalSection');
    }

    public function delete(User $user, PortalSection $section): bool
    {
        return $user->can('Delete:PortalSection');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('DeleteAny:PortalSection');
    }

    public function reorder(User $user): bool
    {
        return $user->can('Reorder:PortalSection');
    }

    public function viewAll(User $user): bool
    {
        return $user->can('ViewAll:PortalSection');
    }

    public function manageAllMembers(User $user): bool
    {
        return $user->can('ManageAllMembers:PortalSection');
    }

    public function viewInPortal(User $user, PortalSection $section): bool
    {
        if ($this->viewAll($user) || $this->manageAllMembers($user)) {
            return true;
        }

        return $section->is_active && $user->portalRoleIn($section) !== null;
    }

    /** See SectionDirectory::canManageMembers(): a section's Portal Admin, or ManageAllMembers. */
    public function manageMembers(User $user, PortalSection $section): bool
    {
        return app(SectionDirectory::class)->canManageMembers($user, $section);
    }
}
