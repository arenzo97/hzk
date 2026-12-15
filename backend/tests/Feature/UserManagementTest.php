<?php

namespace Tests\Feature\UserManagementTest;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Notifications\NewUserNotification;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    $this->superAdminRole = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $this->editorRole = Role::create(['name' => 'editor']);
});

function userManager(): User
{
    $user = User::factory()->create();
    $role = Role::create(['name' => 'user-manager']);
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:User"]));
    }
    $user->assignRole($role);

    return $user;
}

function superAdmin(): User
{
    return User::factory()->create()->assignRole(test()->superAdminRole);
}

function linkMicrosoft(User $user): void
{
    $user->socialiteUsers()->create([
        'provider' => 'microsoft',
        'provider_id' => 'ms-'.$user->id,
        'tenant_id' => 'tenant-1',
    ]);
}

it('stops users without user permissions from managing users', function () {
    $someone = User::factory()->create();
    $this->actingAs(User::factory()->create()->assignRole($this->editorRole));

    $this->get(UserResource::getUrl())->assertForbidden();
    $this->get(UserResource::getUrl('create'))->assertForbidden();
    $this->get(UserResource::getUrl('edit', ['record' => $someone]))->assertForbidden();
});

it('lets a user manager list, create and edit ordinary users', function () {
    $someone = User::factory()->create();
    $this->actingAs(userManager());

    $this->get(UserResource::getUrl())->assertOk();
    $this->get(UserResource::getUrl('create'))->assertOk();
    $this->get(UserResource::getUrl('edit', ['record' => $someone]))->assertOk();
});

it('stops a user manager from editing or deleting a super admin', function () {
    $boss = superAdmin();
    $this->actingAs(userManager());

    $this->get(UserResource::getUrl('edit', ['record' => $boss]))->assertForbidden();
    expect(auth()->user()->can('delete', $boss))->toBeFalse();
});

it('stops a user manager from granting the super admin role', function () {
    $this->actingAs(userManager());

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'Sneaky',
            'last_name' => 'Editor',
            'email' => 'sneaky@example.com',
            'password' => 'password-123',
            'roles' => [$this->superAdminRole->id],
        ])
        ->call('create');

    $created = User::where('email', 'sneaky@example.com')->first();
    expect($created?->hasRole($this->superAdminRole) ?? false)->toBeFalse();
});

it('still lets a user manager grant other roles', function () {
    $this->actingAs(userManager());

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'New',
            'last_name' => 'Editor',
            'email' => 'new@example.com',
            'password' => 'password-123',
            'roles' => [$this->editorRole->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'new@example.com')->first()->hasRole($this->editorRole))->toBeTrue();
});

it('shows the user\'s name in breadcrumbs and titles', function () {
    $this->actingAs(superAdmin());
    $sam = User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith']);

    $this->get(UserResource::getUrl('view', ['record' => $sam]))
        ->assertOk()
        ->assertSeeInOrder(['Users', 'Sam Smith', 'View']);

    $this->get(UserResource::getUrl('edit', ['record' => $sam]))
        ->assertOk()
        ->assertSeeInOrder(['Users', 'Sam Smith', 'Edit']);
});

it('finds users by name and email in global search', function () {
    $this->actingAs(superAdmin());
    User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com']);

    expect(UserResource::getGlobalSearchResults('Smith')->pluck('title')->all())->toBe(['Sam Smith'])
        ->and(UserResource::getGlobalSearchResults('sam@example')->pluck('title')->all())->toBe(['Sam Smith']);
});

it('queues the welcome with the typed password when a user is created', function () {
    Notification::fake();
    $this->actingAs(userManager());

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'Sam',
            'last_name' => 'Smith',
            'email' => 'sam@example.com',
            'password' => 'Typed-Pass-1',
            'roles' => [$this->editorRole->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified(
            FilamentNotification::make()
                ->success()
                ->title('User created')
                ->body('A welcome email is on its way to sam@example.com.'),
        );

    $user = User::where('email', 'sam@example.com')->sole();
    Notification::assertSentTo($user, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === 'Typed-Pass-1');
    expect($user->getRawOriginal('password'))->not->toBe('Typed-Pass-1')
        ->and(Hash::check('Typed-Pass-1', $user->getRawOriginal('password')))->toBeTrue();
});

it('neither logs the typed password nor keeps it on the page', function () {
    Notification::fake();
    Log::spy();
    $this->actingAs(userManager());

    $page = Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'Sam',
            'last_name' => 'Smith',
            'email' => 'sam@example.com',
            'password' => 'Typed-Pass-1',
            'roles' => [$this->editorRole->getKey()],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    Log::shouldNotHaveReceived('info', [Mockery::on(fn ($message): bool => str_contains((string) $message, 'Typed-Pass-1'))]);
    // `data` is the form the admin typed into; nothing else on the page may hold the password.
    expect(json_encode(Arr::except($page->instance()->all(), ['data'])))->not->toContain('Typed-Pass-1');
});

it('lets a super admin grant the super admin role and edit super admins', function () {
    $other = superAdmin();
    $this->actingAs(superAdmin());

    $this->get(UserResource::getUrl('edit', ['record' => $other]))->assertOk();

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'Second',
            'last_name' => 'Admin',
            'email' => 'second@example.com',
            'password' => 'password-123',
            'roles' => [$this->superAdminRole->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'second@example.com')->first()->hasRole($this->superAdminRole))->toBeTrue();
});

it('skips super admins when a user manager bulk deletes', function () {
    $boss = superAdmin();
    $ordinary = User::factory()->create();
    $this->actingAs(userManager());

    Livewire::test(ListUsers::class)
        ->callTableBulkAction(DeleteBulkAction::class, [$boss, $ordinary]);

    $this->assertModelExists($boss);
    $this->assertModelMissing($ordinary);
});

it('keeps the password when a user is saved with a blank one', function () {
    $someone = User::factory()->create(['password' => 'original-pass'])->assignRole($this->editorRole);
    $hash = $someone->fresh()->password;
    $this->actingAs(userManager());

    Livewire::test(EditUser::class, ['record' => $someone->getRouteKey()])
        ->fillForm(['first_name' => 'Renamed', 'password' => ''])
        ->call('save')
        ->assertHasNoFormErrors();

    $someone->refresh();
    expect($someone->first_name)->toBe('Renamed')
        ->and($someone->password)->toBe($hash);
});

it('saves an sso-only user who has no password', function () {
    $someone = User::factory()->create(['password' => null])->assignRole($this->editorRole);
    $this->actingAs(userManager());

    Livewire::test(EditUser::class, ['record' => $someone->getRouteKey()])
        ->fillForm(['first_name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    $someone->refresh();
    expect($someone->first_name)->toBe('Renamed')
        ->and($someone->hasPassword())->toBeFalse();
});

it('still requires a password when creating a user', function () {
    $this->actingAs(userManager());

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'No',
            'last_name' => 'Password',
            'email' => 'nopass@example.com',
            'password' => '',
        ])
        ->call('create')
        ->assertHasFormErrors(['password' => 'required']);
});

it('lets a super admin unlink a user who has a password', function () {
    $someone = User::factory()->create();
    linkMicrosoft($someone);
    $this->actingAs(superAdmin());

    Livewire::test(EditUser::class, ['record' => $someone->getRouteKey()])
        ->assertActionVisible('unlinkMicrosoft')
        ->callAction('unlinkMicrosoft');

    expect($someone->socialiteUsers()->count())->toBe(0);
});

it('hides unlink for a passwordless user and for non super admins', function () {
    $passwordless = User::factory()->create(['password' => null]);
    linkMicrosoft($passwordless);
    $withPassword = User::factory()->create();
    linkMicrosoft($withPassword);

    $this->actingAs(superAdmin());
    Livewire::test(EditUser::class, ['record' => $passwordless->getRouteKey()])
        ->assertActionHidden('unlinkMicrosoft');
    expect($passwordless->socialiteUsers()->count())->toBe(1);

    $this->actingAs(userManager());
    Livewire::test(EditUser::class, ['record' => $withPassword->getRouteKey()])
        ->assertActionHidden('unlinkMicrosoft');
    expect($withPassword->socialiteUsers()->count())->toBe(1);
});

it('does not offer email verified at on the edit form', function () {
    $someone = User::factory()->create();
    $this->actingAs(userManager());

    Livewire::test(EditUser::class, ['record' => $someone->getRouteKey()])
        ->assertFormFieldDoesNotExist('email_verified_at');
});

it('shows when an account was linked instead of email verified at on the user list', function () {
    $linked = User::factory()->create();
    linkMicrosoft($linked);
    $passwordOnly = User::factory()->create();
    $this->actingAs(userManager());

    Livewire::test(ListUsers::class)
        ->assertTableColumnDoesNotExist('email_verified_at')
        ->assertTableColumnExists('socialite_users_min_created_at')
        ->assertTableColumnStateSet('socialite_users_min_created_at', $linked->socialiteUsers()->first()->created_at, $linked)
        ->assertTableColumnStateNotSet('socialite_users_min_created_at', $linked->socialiteUsers()->first()->created_at, $passwordOnly);
});

it('shows when an account was linked instead of email verified at on the view page', function () {
    $linked = User::factory()->create();
    linkMicrosoft($linked);
    $passwordOnly = User::factory()->create();
    $this->actingAs(userManager());

    Livewire::test(ViewUser::class, ['record' => $linked->getRouteKey()])
        ->assertSee('Account linked')
        ->assertDontSee('Email verified at')
        ->assertSee($linked->socialiteUsers()->first()->created_at->format('M j, Y'));

    Livewire::test(ViewUser::class, ['record' => $passwordOnly->getRouteKey()])
        ->assertSee('Account linked')
        ->assertDontSee('Email verified at');
});
