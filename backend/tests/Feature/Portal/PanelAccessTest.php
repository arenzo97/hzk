<?php

use App\Enums\PortalRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\PortalSection;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function joinSection(User $user, PortalSection $section): void
{
    $user->portalSections()->attach($section, ['role' => PortalRole::Member->value]);
}

it('refuses a user with no role and no sections from both panels', function () {
    $user = User::factory()->create();

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    expect($user->canAccessPanel(Filament::getPanel('portal')))->toBeFalse();

    $this->actingAs($user);
    expect($this->get('http://admin.hzk.test/')->status())->toBeIn([302, 403]);
    expect($this->get('http://portal.hzk.test/')->status())->toBeIn([302, 403]);
});

it('lets a role-less member of an active section into the portal but not admin', function () {
    $user = User::factory()->create();
    joinSection($user, PortalSection::factory()->create());

    $this->actingAs($user);

    $this->get('http://portal.hzk.test/')->assertOk();
    $this->get('http://admin.hzk.test/')->assertForbidden();
    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
});

it('refuses the portal to a member of an inactive section only', function () {
    $user = User::factory()->create();
    joinSection($user, PortalSection::factory()->inactive()->create());

    $this->actingAs($user);

    $this->get('http://portal.hzk.test/')->assertForbidden();
});

it('lets a user with any role into admin but not the portal without membership', function () {
    $user = User::factory()->create()->assignRole(Role::create(['name' => 'editor']));

    $this->actingAs($user);

    $this->get('http://admin.hzk.test/')->assertSuccessful();
    $this->get('http://portal.hzk.test/')->assertForbidden();
});

it('treats panel_user as a role for admin access', function () {
    $user = User::factory()->create()->assignRole(Role::create(['name' => 'panel_user']));

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();
});

it('lets a super admin into both panels', function () {
    $user = User::factory()->create()->assignRole(Role::create(['name' => config('filament-shield.super_admin.name')]));

    $this->actingAs($user);

    $this->get('http://admin.hzk.test/')->assertSuccessful();
    $this->get('http://portal.hzk.test/')->assertOk();
});

it('lets a holder of ViewAll:PortalSection into the portal', function () {
    $role = Role::create(['name' => 'portal-viewer']);
    $role->givePermissionTo(Permission::create(['name' => 'ViewAll:PortalSection']));
    $user = User::factory()->create()->assignRole($role);

    expect($user->canAccessPanel(Filament::getPanel('portal')))->toBeTrue();
});

it('requires roles when creating or editing a user', function () {
    Filament::setCurrentPanel('admin');
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $this->actingAs(User::factory()->create()->assignRole($role));

    Livewire::test(CreateUser::class)
        ->fillForm([
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com', 'password' => 'secret-pass-1',
            'roles' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['roles' => 'required']);

    $target = User::factory()->create()->assignRole($role);
    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['roles' => []])
        ->call('save')
        ->assertHasFormErrors(['roles' => 'required']);
});

it('lists users without a role', function () {
    $orphan = User::factory()->create(['email' => 'orphan@example.com']);
    User::factory()->create()->assignRole(Role::create(['name' => 'editor']));

    $this->artisan('portal:users-without-role')
        ->expectsOutputToContain('orphan@example.com')
        ->assertSuccessful();
});

it('says so when every user has a role', function () {
    User::factory()->create()->assignRole(Role::create(['name' => 'editor']));

    $this->artisan('portal:users-without-role')
        ->expectsOutput('Every user has a role.')
        ->assertSuccessful();
});

it('lets a holder of ManageAllMembers:PortalSection into the portal', function () {
    $role = Role::create(['name' => 'member-manager']);
    $role->givePermissionTo(Permission::create(['name' => 'ManageAllMembers:PortalSection']));
    $user = User::factory()->create()->assignRole($role);

    expect($user->canAccessPanel(Filament::getPanel('portal')))->toBeTrue();
});
