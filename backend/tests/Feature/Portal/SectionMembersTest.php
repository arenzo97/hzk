<?php

namespace Tests\Feature\Portal\SectionMembersTest;

use App\Enums\PortalRole;
use App\Mail\PortalAddedMail;
use App\Mail\PortalInviteMail;
use App\Models\MailTemplate;
use App\Models\PortalSection;
use App\Models\User;
use App\Notifications\PortalAddedNotification;
use App\Notifications\PortalInviteNotification;
use App\Portal\Sections\InviteResult;
use App\Portal\Sections\LastAdminException;
use App\Portal\Sections\SectionMembers;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->admin = User::factory()->create();
    $this->section->members()->attach($this->admin, ['role' => PortalRole::Admin->value]);
    $this->members = app(SectionMembers::class);
});

it('creates a role-less passwordless user for a new email and sends the invite', function () {
    $result = $this->members->invite($this->section, 'New.Person@Example.com', 'New', 'Person', PortalRole::Member, $this->admin);

    $user = User::where('email', 'new.person@example.com')->first();

    expect($result)->toBe(InviteResult::Invited)
        ->and($user->hasPassword())->toBeFalse()
        ->and($user->roles)->toBeEmpty()
        ->and($user->portalRoleIn($this->section))->toBe(PortalRole::Member)
        ->and($this->members->isPending($user))->toBeTrue();
    Notification::assertSentTo($user, PortalInviteNotification::class);
});

it('requires names only for a new email', function () {
    expect(fn () => $this->members->invite($this->section, 'new@example.com', null, 'Person', PortalRole::Member, $this->admin))
        ->toThrow(\InvalidArgumentException::class);
    expect(User::where('email', 'new@example.com')->exists())->toBeFalse();

    $existing = User::factory()->create(['email' => 'ana@example.com']);
    $result = $this->members->invite($this->section, 'ana@example.com', null, null, PortalRole::Member, $this->admin);

    expect($result)->toBe(InviteResult::Added)
        ->and($existing->portalRoleIn($this->section))->toBe(PortalRole::Member);
});

it('adds an existing user matched case-insensitively', function () {
    $ana = User::factory()->create(['email' => 'ana@example.com']);
    $count = User::count();

    $result = $this->members->invite($this->section, 'Ana@Example.com', 'X', 'Y', PortalRole::Member, $this->admin);

    expect($result)->toBe(InviteResult::Added)->and(User::count())->toBe($count);
    Notification::assertSentTo($ana, PortalAddedNotification::class);
    Notification::assertNotSentTo($ana, PortalInviteNotification::class);
});

it('changes nothing for an existing member', function () {
    $ana = User::factory()->create(['email' => 'ana@example.com']);
    $this->section->members()->attach($ana, ['role' => PortalRole::Member->value]);

    $result = $this->members->invite($this->section, 'ana@example.com', null, null, PortalRole::Admin, $this->admin);

    expect($result)->toBe(InviteResult::AlreadyMember)
        ->and($ana->portalRoleIn($this->section))->toBe(PortalRole::Member);
    Notification::assertNothingSent();
});

it('still sends the invite when the template is disabled', function () {
    foreach ([PortalInviteMail::class, PortalAddedMail::class] as $mailable) {
        $template = MailTemplate::findOrCreateFor($mailable);
        $template->update(['settings' => ['enabled' => false] + $template->settings]);
    }
    User::factory()->create(['email' => 'ana@example.com']);

    $this->members->invite($this->section, 'new@example.com', 'New', 'Person', PortalRole::Member, $this->admin);
    $this->members->invite($this->section, 'ana@example.com', null, null, PortalRole::Member, $this->admin);

    Notification::assertSentTimes(PortalInviteNotification::class, 1);
    Notification::assertSentTimes(PortalAddedNotification::class, 1);
});

it('refuses to let the last admin remove or demote themselves', function () {
    expect(fn () => $this->members->remove($this->section, $this->admin, $this->admin))->toThrow(LastAdminException::class);
    expect(fn () => $this->members->changeRole($this->section, $this->admin, PortalRole::Member, $this->admin))->toThrow(LastAdminException::class);

    expect($this->admin->portalRoleIn($this->section))->toBe(PortalRole::Admin);
});

it('lets an HZK admin or a second admin through', function () {
    $this->members->changeRole($this->section, $this->admin, PortalRole::Member, User::factory()->create(), asHzkAdmin: true);
    expect($this->admin->portalRoleIn($this->section))->toBe(PortalRole::Member);

    $this->members->remove($this->section, $this->admin, $this->admin, asHzkAdmin: true);
    expect($this->admin->portalRoleIn($this->section))->toBeNull();
});

it('lets an admin step down when another admin remains, and others remove admins', function () {
    $other = User::factory()->create();
    $this->section->members()->attach($other, ['role' => PortalRole::Admin->value]);

    $this->members->changeRole($this->section, $this->admin, PortalRole::Member, $this->admin);
    expect($this->admin->portalRoleIn($this->section))->toBe(PortalRole::Member);

    $this->members->remove($this->section, $other, $this->admin);
    expect($other->portalRoleIn($this->section))->toBeNull();
});

it('resends with a fresh token and the old one stops working', function () {
    $this->members->invite($this->section, 'new@example.com', 'New', 'Person', PortalRole::Member, $this->admin);
    $user = User::where('email', 'new@example.com')->first();
    $old = null;
    Notification::assertSentTo($user, PortalInviteNotification::class, function ($n) use (&$old) {
        $old = $n->token;

        return true;
    });

    Notification::fake();
    $this->members->resendInvite($this->section, $user);

    $new = null;
    Notification::assertSentTo($user, PortalInviteNotification::class, function ($n) use (&$new) {
        $new = $n->token;

        return true;
    });
    $broker = Password::broker('invites');

    expect($new)->not->toBe($old)
        ->and($broker->tokenExists($user, $old))->toBeFalse()
        ->and($broker->tokenExists($user, $new))->toBeTrue();
});

it('only resends to pending members of the section', function () {
    $active = User::factory()->create();
    $this->section->members()->attach($active, ['role' => PortalRole::Member->value]);
    $stranger = User::factory()->create(['password' => null]);

    expect(fn () => $this->members->resendInvite($this->section, $active))->toThrow(\InvalidArgumentException::class);
    expect(fn () => $this->members->resendInvite($this->section, $stranger))->toThrow(\InvalidArgumentException::class);
    Notification::assertNothingSent();
});

it('treats a user who has logged in as not pending', function () {
    $user = User::factory()->create(['password' => null, 'last_login_at' => now()]);

    expect($this->members->isPending($user))->toBeFalse();
});

it('never treats a role holder as pending, so resend refuses them', function () {
    Role::create(['name' => 'editor', 'guard_name' => 'web']);
    $user = User::factory()->create(['password' => null, 'last_login_at' => null]);
    $user->assignRole('editor');
    $this->section->members()->attach($user, ['role' => PortalRole::Member->value]);

    expect($this->members->isPending($user))->toBeFalse();
    expect(fn () => $this->members->resendInvite($this->section, $user))->toThrow(\InvalidArgumentException::class);
    Notification::assertNothingSent();
});
