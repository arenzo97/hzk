<?php

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function viewAllUser(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate(['name' => 'viewer', 'guard_name' => 'web'])
        ->givePermissionTo(Permission::firstOrCreate(['name' => 'ViewAll:PortalSection', 'guard_name' => 'web'])));

    return $user;
}

it('lists a member their active sections in order', function () {
    $second = PortalSection::factory()->create(['sort' => 2]);
    $first = PortalSection::factory()->create(['sort' => 1]);
    $inactive = PortalSection::factory()->inactive()->create(['sort' => 0]);
    $other = PortalSection::factory()->create();
    $user = User::factory()->create();
    foreach ([$second, $first, $inactive] as $section) {
        $user->portalSections()->attach($section, ['role' => PortalRole::Member->value]);
    }

    expect(app(SectionDirectory::class)->visibleTo($user)->pluck('id')->all())
        ->toBe([$first->id, $second->id])
        ->not->toContain($other->id);
});

it('lists every section, inactive included, to a viewAll holder', function () {
    $b = PortalSection::factory()->create(['sort' => 2]);
    $a = PortalSection::factory()->inactive()->create(['sort' => 1]);

    expect(app(SectionDirectory::class)->visibleTo(viewAllUser())->pluck('id')->all())
        ->toBe([$a->id, $b->id]);
});

it('lists nothing to a user with no memberships', function () {
    PortalSection::factory()->create();

    expect(app(SectionDirectory::class)->visibleTo(User::factory()->create()))->toBeEmpty();
});

it('finds a visible section by slug', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();
    $user->portalSections()->attach($section, ['role' => PortalRole::Member->value]);

    expect(app(SectionDirectory::class)->findForUser($user, $section->slug)->is($section))->toBeTrue();
    expect(app(SectionDirectory::class)->findForUser(viewAllUser(), $section->slug)->is($section))->toBeTrue();
});

it('404s for a non-member, an inactive section and an unknown slug', function () {
    $section = PortalSection::factory()->create();
    $inactive = PortalSection::factory()->inactive()->create();
    $member = User::factory()->create();
    $member->portalSections()->attach($inactive, ['role' => PortalRole::Member->value]);
    $directory = app(SectionDirectory::class);

    expect(fn () => $directory->findForUser(User::factory()->create(), $section->slug))->toThrow(NotFoundHttpException::class);
    expect(fn () => $directory->findForUser($member, $inactive->slug))->toThrow(NotFoundHttpException::class);
    expect(fn () => $directory->findForUser($member, 'nope'))->toThrow(NotFoundHttpException::class);
});

function superAdminUser(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate(['name' => config('filament-shield.super_admin.name'), 'guard_name' => 'web']));

    return $user;
}

function manageAllUser(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate(['name' => 'member-manager', 'guard_name' => 'web'])
        ->givePermissionTo(Permission::firstOrCreate(['name' => 'ManageAllMembers:PortalSection', 'guard_name' => 'web'])));

    return $user;
}

it('lets a super admin manage members of any section', function () {
    $directory = app(SectionDirectory::class);

    expect($directory->canManageMembers(superAdminUser(), PortalSection::factory()->create()))->toBeTrue();
    expect($directory->canManageMembers(superAdminUser(), PortalSection::factory()->inactive()->create()))->toBeTrue();
});

it('lets a ManageAllMembers holder see and manage every section without being a member', function () {
    $directory = app(SectionDirectory::class);
    $active = PortalSection::factory()->create(['sort' => 2]);
    $inactive = PortalSection::factory()->inactive()->create(['sort' => 1]);
    $user = manageAllUser();

    expect($directory->canManageMembers($user, $active))->toBeTrue();
    expect($directory->canManageMembers($user, $inactive))->toBeTrue();
    expect($user->can('viewInPortal', $inactive))->toBeTrue();
    expect($user->can('viewAll', PortalSection::class))->toBeFalse();
    expect($directory->visibleTo($user)->pluck('id')->all())->toBe([$inactive->id, $active->id]);
    expect($directory->findForUser($user, $inactive->slug)->is($inactive))->toBeTrue();
});

it('gives a viewAll holder or an inactive-section admin no member management', function () {
    $directory = app(SectionDirectory::class);
    $section = PortalSection::factory()->create();
    $inactive = PortalSection::factory()->inactive()->create();
    $admin = User::factory()->create();
    $admin->portalSections()->attach($inactive, ['role' => PortalRole::Admin->value]);
    $member = viewAllUser();
    $member->portalSections()->attach($section, ['role' => PortalRole::Member->value]);

    expect($directory->canManageMembers(viewAllUser(), $section))->toBeFalse();
    expect($directory->canManageMembers($member, $section))->toBeFalse();
    expect($directory->canManageMembers($admin, $inactive))->toBeFalse();
});
