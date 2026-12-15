<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CalendarEntry;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/** Every admin ability is Manage:CalendarEntry. Section rules live in CalendarEntries, never here. */
class CalendarEntryPolicy
{
    use HandlesAuthorization;

    public function manage(User $user): bool
    {
        return $user->can('Manage:CalendarEntry');
    }

    public function viewAny(User $user): bool
    {
        return $this->manage($user);
    }

    public function view(User $user, CalendarEntry $entry): bool
    {
        return $this->manage($user);
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function update(User $user, CalendarEntry $entry): bool
    {
        return $this->manage($user);
    }

    public function delete(User $user, CalendarEntry $entry): bool
    {
        return $this->manage($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->manage($user);
    }
}
