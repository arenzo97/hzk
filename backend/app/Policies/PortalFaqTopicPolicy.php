<?php

namespace App\Policies;

use App\Models\PortalFaqTopic;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class PortalFaqTopicPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:PortalFaqTopic');
    }

    public function view(User $user, PortalFaqTopic $topic): bool
    {
        return $user->can('View:PortalFaqTopic');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:PortalFaqTopic');
    }

    public function update(User $user, PortalFaqTopic $topic): bool
    {
        return $user->can('Update:PortalFaqTopic');
    }

    public function delete(User $user, PortalFaqTopic $topic): bool
    {
        return $user->can('Delete:PortalFaqTopic');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('DeleteAny:PortalFaqTopic');
    }

    public function reorder(User $user): bool
    {
        return $user->can('Reorder:PortalFaqTopic');
    }
}
