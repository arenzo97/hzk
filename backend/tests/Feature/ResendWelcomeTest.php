<?php

namespace Tests\Feature\ResendWelcomeTest;

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use App\Notifications\NewUserNotification;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    Notification::fake();
});

/** @param array<int, string> $actions */
function actAs(array $actions = ['ViewAny', 'View', 'Update']): User
{
    $role = Role::create(['name' => 'manager']);

    foreach ($actions as $action) {
        $role->givePermissionTo(Permission::findOrCreate("{$action}:User"));
    }

    $admin = User::factory()->create();
    $admin->assignRole($role);
    test()->actingAs($admin);

    return $admin;
}

function sam(array $attributes = []): User
{
    return User::factory()->create($attributes + ['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com', 'password' => 'Old-Pass-1']);
}

function page(User $user): Testable
{
    return Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()]);
}

it('records the last login', function () {
    $sam = sam();
    expect($sam->last_login_at)->toBeNull();

    Auth::login($sam);

    expect($sam->fresh()->last_login_at)->not->toBeNull();
});

it('shows the button only until the user has logged in', function () {
    actAs();
    $sam = sam();

    page($sam)->assertActionVisible('sendWelcome');

    $sam->forceFill(['last_login_at' => now()])->save();

    page($sam)->assertActionHidden('sendWelcome');
});

it('needs the update permission to show the button', function () {
    actAs(['ViewAny', 'View']);

    page(sam())->assertActionHidden('sendWelcome');
});

it('keeps the password and sends no copies when resent without a password', function () {
    actAs();
    $editor = Role::create(['name' => 'editor']);
    User::factory()->create()->assignRole($editor);
    MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => true, 'also_send_to_role_ids' => [$editor->id]]]);
    $sam = sam();

    page($sam)
        ->callAction('sendWelcome', data: ['set_password' => false])
        ->assertHasNoActionErrors()
        ->assertNotified('Welcome email on its way to sam@example.com');

    Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === null);
    Notification::assertSentTimes(NewUserNotification::class, 1);
    expect(Hash::check('Old-Pass-1', $sam->fresh()->password))->toBeTrue();
});

it('sets and includes a new password when resent with one', function () {
    actAs();
    $sam = sam();

    page($sam)
        ->callAction('sendWelcome', data: ['set_password' => true, 'password' => 'New-Pass-123'])
        ->assertHasNoActionErrors();

    Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === 'New-Pass-123');
    expect(Hash::check('New-Pass-123', $sam->fresh()->password))->toBeTrue();
});

it('prefills and validates the new password', function () {
    actAs();
    $sam = sam();

    page($sam)
        ->mountAction('sendWelcome')
        ->assertSchemaStateSet(['set_password' => false])
        ->tap(fn ($page) => expect(strlen((string) $page->instance()->mountedActions[0]['data']['password']))->toBeGreaterThanOrEqual(12))
        ->setActionData(['set_password' => true, 'password' => 'short'])
        ->callMountedAction()
        ->assertHasActionErrors(['password']);

    Notification::assertNothingSent();
    expect(Hash::check('Old-Pass-1', $sam->fresh()->password))->toBeTrue();
});

it('warns and sends nothing when the template is switched off', function () {
    actAs();
    MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => false]]);
    $sam = sam();

    page($sam)
        ->callAction('sendWelcome', data: ['set_password' => true, 'password' => 'New-Pass-123'])
        ->assertNotified('The welcome email is switched off');

    Notification::assertNothingSent();
    expect(Hash::check('Old-Pass-1', $sam->fresh()->password))->toBeTrue();
});

it('rechecks the permission when the action runs', function () {
    actAs();
    $sam = sam();
    $page = page($sam)->mountAction('sendWelcome');

    $this->actingAs(User::factory()->create());

    $page->callMountedAction()->assertForbidden();
    Notification::assertNothingSent();
});
