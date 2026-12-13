<?php

namespace App\Policies;

use App\Models\PortalFeedback;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/** Admin inbox only; there is no create or edit. Update covers resolving and reopening. */
class PortalFeedbackPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:PortalFeedback');
    }

    public function view(User $user, PortalFeedback $feedback): bool
    {
        return $user->can('View:PortalFeedback');
    }

    public function update(User $user, PortalFeedback $feedback): bool
    {
        return $user->can('Update:PortalFeedback');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('DeleteAny:PortalFeedback');
    }

    public function delete(User $user, PortalFeedback $feedback): bool
    {
        return $user->can('Delete:PortalFeedback');
    }
}
