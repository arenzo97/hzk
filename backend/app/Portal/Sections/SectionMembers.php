<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use App\Enums\PortalRole;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Notifications\PortalAddedNotification;
use App\Notifications\PortalInviteNotification;
use App\Portal\People\People;
use App\Portal\Rotas\RotaCleanup;
use App\Portal\Tags;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;

/**
 * Inviting people to a portal section and changing their membership. The data rules live
 * here; who may call it is checked by the caller (SectionDirectory::canManageMembers()).
 */
class SectionMembers
{
    public const BROKER = 'invites';

    public function invite(PortalSection $section, string $email, ?string $firstName, ?string $lastName, PortalRole $role, User $invitedBy): InviteResult
    {
        $email = mb_strtolower(trim($email));

        $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($existing === null && (blank($firstName) || blank($lastName))) {
            throw new InvalidArgumentException('First and last name are required for a new person.');
        }

        if ($existing?->portalSections()->whereKey($section->getKey())->exists()) {
            return InviteResult::AlreadyMember;
        }

        $user = DB::transaction(function () use ($existing, $email, $firstName, $lastName, $section, $role, $invitedBy): User {
            // New accounts get no password and, deliberately, no role: portal only.
            $user = $existing ?? User::create(['first_name' => trim((string) $firstName), 'last_name' => trim((string) $lastName), 'email' => $email]);

            // An account-less person with this email is linked, not duplicated (see People::forUser).
            // They may already be in the section; then only the role is brought up to date.
            $section->members()->sync([app(People::class)->forUser($user)->getKey() => ['role' => $role->value, 'invited_by' => $invitedBy->getKey()]], false);

            return $user;
        });

        if ($existing !== null) {
            $user->notify(new PortalAddedNotification($section));

            return InviteResult::Added;
        }

        $user->notify(new PortalInviteNotification($section, $invitedBy, Password::broker(self::BROKER)->createToken($user)));

        return InviteResult::Invited;
    }

    /** Adds someone who has no account, reusing an account-less person with the same email. */
    public function addWithoutAccount(PortalSection $section, string $firstName, string $lastName, ?string $email, ?string $phone, User $actor): Person
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        $email = blank($email) ? null : mb_strtolower(trim($email));
        $phone = blank($phone) ? null : trim($phone);

        if ($firstName === '' || $lastName === '') {
            throw new InvalidArgumentException('First and last name are required.');
        }

        if ($email !== null && User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw new InvalidArgumentException('That email belongs to someone already. Invite them instead.');
        }

        return DB::transaction(function () use ($section, $firstName, $lastName, $email, $phone, $actor): Person {
            $person = $email === null ? null : app(People::class)->findByEmail($email);

            if ($person !== null && $person->hasAccount()) {
                throw new InvalidArgumentException('That email belongs to someone already. Invite them instead.');
            }

            $person ??= Person::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone,
                'created_by' => $actor->getKey(),
            ]);

            if (! $section->members()->whereKey($person->getKey())->exists()) {
                $section->members()->attach($person->getKey(), ['role' => PortalRole::Member->value, 'invited_by' => $actor->getKey()]);
            }

            return $person;
        });
    }

    /** Gives an account-less person an account (pending) and sends the usual invite. */
    public function inviteExisting(PortalSection $section, Person $person, string $email, User $invitedBy): InviteResult
    {
        $email = mb_strtolower(trim($email));

        if (! $section->members()->whereKey($person->getKey())->exists()) {
            throw new InvalidArgumentException('That person is not in this section.');
        }

        if ($person->hasAccount()) {
            throw new InvalidArgumentException('That person already has an account.');
        }

        if ($email === '') {
            throw new InvalidArgumentException('An email is required to send an invite.');
        }

        $other = app(People::class)->findByEmail($email);

        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists() || ($other !== null && ! $other->is($person))) {
            throw new InvalidArgumentException('That email belongs to someone already.');
        }

        $user = DB::transaction(function () use ($person, $email): User {
            $person->forceFill(['email' => $email])->save();

            $user = User::create(['first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => $email]);
            $user->forceFill(['person_id' => $person->getKey()])->save();

            return $user;
        });

        $person->setRelation('user', $user);

        $user->notify(new PortalInviteNotification($section, $invitedBy, Password::broker(self::BROKER)->createToken($user)));

        return InviteResult::Invited;
    }

    public function changeRole(PortalSection $section, Person $member, PortalRole $role, User $actor, bool $asHzkAdmin = false): void
    {
        if ($role === PortalRole::Admin && ! $member->hasAccount()) {
            throw new InvalidArgumentException('Only people with an account can be Portal Admins.');
        }

        $this->guardLastAdmin($section, $member, $actor, $asHzkAdmin);

        $section->members()->updateExistingPivot($member->getKey(), ['role' => $role->value]);
    }

    public function remove(PortalSection $section, Person $member, User $actor, bool $asHzkAdmin = false): void
    {
        $this->guardLastAdmin($section, $member, $actor, $asHzkAdmin);

        DB::transaction(function () use ($section, $member): void {
            $section->members()->detach($member->getKey());

            // Rota rows are still keyed to users until they move to people.
            if (($user = $member->user) !== null) {
                app(RotaCleanup::class)->memberLeft($section, $user);
            }

            app(People::class)->pruneOrphan($member);
        });
    }

    /**
     * @param  array<int, mixed>  $tags
     * @return list<string> the tags as stored
     */
    public function setTags(PortalSection $section, Person $member, array $tags): array
    {
        $tags = Tags::normalise($tags);

        $section->members()->updateExistingPivot($member->getKey(), ['tags' => $tags]);

        return $tags;
    }

    /** Sends the invite again with a fresh link; the previous link stops working. */
    public function resendInvite(PortalSection $section, Person $member): void
    {
        $membership = $section->members()->whereKey($member->getKey())->first();
        $user = $member->user;

        if ($membership === null || $user === null || ! $this->isPending($user)) {
            throw new InvalidArgumentException('Only people who have not yet joined can be sent a new invite.');
        }

        $invitedBy = $membership->pivot->invited_by ? User::find($membership->pivot->invited_by) : null;

        $user->notify(new PortalInviteNotification($section, $invitedBy, Password::broker(self::BROKER)->createToken($user)));
    }

    /** Invited but never signed in, no password set, and no admin-panel role. */
    public function isPending(User $user): bool
    {
        return $user->last_login_at === null && ! $user->hasPassword() && ! $user->hasHzkRole();
    }

    /** A member whose account is still pending. People without an account are never pending. */
    public function isPendingMember(Person $member): bool
    {
        return $member->user !== null && $this->isPending($member->user);
    }

    private function guardLastAdmin(PortalSection $section, Person $member, User $actor, bool $asHzkAdmin): void
    {
        if ($asHzkAdmin || $actor->person_id === null || (int) $actor->person_id !== (int) $member->getKey()) {
            return;
        }

        if ($actor->portalRoleIn($section) === PortalRole::Admin && $section->admins()->count() <= 1) {
            throw new LastAdminException;
        }
    }
}
