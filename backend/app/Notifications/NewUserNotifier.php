<?php

namespace App\Notifications;

use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

/**
 * Queues the "New user added" email for a newly created account: to the new user (with the
 * password, when there is one) and, when the template says so, a copy without the password to
 * each member of the chosen roles. Dispatched after the surrounding transaction commits.
 */
class NewUserNotifier
{
    /**
     * @param  bool  $copies  send the "Also send to" copies (false when resending to the user)
     * @return bool whether anything was queued (false when the template is switched off or there's no email)
     */
    public function send(User $newUser, ?string $password, bool $copies = true): bool
    {
        if (! $this->isEnabled() || blank($newUser->email)) {
            return false;
        }

        $newUser->notify(new NewUserNotification($newUser, $password));

        $members = $copies
            ? $this->roleMembers(MailTemplate::findOrCreateFor(NewUserMail::class)->alsoSendToRoleIds(), $newUser)
            : collect();

        if ($members->isNotEmpty()) {
            Notification::send($members, new NewUserNotification($newUser, null));
        }

        return true;
    }

    public function isEnabled(): bool
    {
        return MailTemplate::findOrCreateFor(NewUserMail::class)->isEnabled();
    }

    /**
     * Users holding any of the roles (ignoring roles that no longer exist), without the new user.
     *
     * @param  array<int, int>  $roleIds
     * @return Collection<int, User>
     */
    private function roleMembers(array $roleIds, User $newUser)
    {
        $roleIds = Role::query()->whereIn('id', $roleIds)->pluck('id')->all();

        if ($roleIds === []) {
            return collect();
        }

        return User::role($roleIds)
            ->whereKeyNot($newUser->getKey())
            ->whereNotNull('email')
            ->get()
            ->unique('id')
            ->values();
    }
}
