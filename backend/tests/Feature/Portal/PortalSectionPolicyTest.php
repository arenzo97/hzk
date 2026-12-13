<?php

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function policyUser(bool $viewAll): User
{
    $user = User::factory()->create();

    if ($viewAll) {
        $permission = Permission::firstOrCreate(['name' => 'ViewAll:PortalSection', 'guard_name' => 'web']);
        $user->assignRole(Role::firstOrCreate(['name' => 'viewer', 'guard_name' => 'web'])->givePermissionTo($permission));
    }

    return $user;
}

it('decides portal view and member management per case', function (?PortalRole $role, bool $viewAll, bool $active, bool $view, bool $manage) {
    $section = PortalSection::factory()->create(['is_active' => $active]);
    $user = policyUser($viewAll);

    if ($role) {
        $user->portalSections()->attach($section, ['role' => $role->value]);
    }

    expect($user->can('viewInPortal', $section))->toBe($view);
    expect($user->can('manageMembers', $section))->toBe($manage);
    expect($user->can('viewAll', PortalSection::class))->toBe($viewAll);
})->with([
    'member' => [PortalRole::Member, false, true, true, false],
    'portal admin' => [PortalRole::Admin, false, true, true, true],
    'non-member' => [null, false, true, false, false],
    'member of inactive section' => [PortalRole::Member, false, false, false, false],
    'portal admin of inactive section' => [PortalRole::Admin, false, false, false, false],
    'viewAll non-member' => [null, true, true, true, false],
    'viewAll non-member, inactive' => [null, true, false, true, false],
    'viewAll and portal admin' => [PortalRole::Admin, true, true, true, true],
]);

it('checks admin-side abilities against Shield permissions', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();

    expect($user->can('viewAny', PortalSection::class))->toBeFalse();
    expect($user->can('update', $section))->toBeFalse();

    $role = Role::firstOrCreate(['name' => 'editor', 'guard_name' => 'web']);
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'] as $ability) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => "$ability:PortalSection", 'guard_name' => 'web']));
    }
    $user->assignRole($role);
    $user = $user->fresh();

    foreach (['viewAny', 'create', 'deleteAny'] as $ability) {
        expect($user->can($ability, PortalSection::class))->toBeTrue();
    }
    foreach (['view', 'update', 'delete'] as $ability) {
        expect($user->can($ability, $section))->toBeTrue();
    }
    expect($user->can('viewAll', PortalSection::class))->toBeFalse();
});
