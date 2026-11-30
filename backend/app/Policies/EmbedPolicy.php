<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Embed;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EmbedPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Embed');
    }

    public function view(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('View:Embed');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Embed');
    }

    public function update(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('Update:Embed');
    }

    public function delete(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('Delete:Embed');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:Embed');
    }

    public function restore(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('Restore:Embed');
    }

    public function forceDelete(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('ForceDelete:Embed');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Embed');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Embed');
    }

    public function replicate(AuthUser $authUser, Embed $embed): bool
    {
        return $authUser->can('Replicate:Embed');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Embed');
    }
}
