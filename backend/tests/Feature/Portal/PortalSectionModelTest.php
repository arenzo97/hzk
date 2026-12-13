<?php

namespace Tests\Feature\Portal\PortalSectionModelTest;

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

it('returns admins and resolves the role of a member', function () {
    $section = PortalSection::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();

    $section->members()->attach($admin, ['role' => PortalRole::Admin->value]);
    $section->members()->attach($member, ['role' => PortalRole::Member->value]);

    expect($section->admins->pluck('id')->all())->toBe([$admin->id])
        ->and($admin->portalRoleIn($section))->toBe(PortalRole::Admin)
        ->and($member->portalRoleIn($section))->toBe(PortalRole::Member)
        ->and($admin->portalSections->pluck('id')->all())->toBe([$section->id]);
});

it('returns null for a non-member', function () {
    $section = PortalSection::factory()->create();

    expect(User::factory()->create()->portalRoleIn($section))->toBeNull();
});

it('rejects adding the same user twice', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();

    $section->members()->attach($user, ['role' => 'member']);
    $section->members()->attach($user, ['role' => 'admin']);
})->throws(UniqueConstraintViolationException::class);

it('removes memberships when a section is deleted', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();
    $section->members()->attach($user, ['role' => 'member']);

    $section->delete();

    expect($user->portalSections()->count())->toBe(0)
        ->and(\DB::table('portal_section_user')->count())->toBe(0);
});

it('lists active sections ordered by sort then id', function () {
    $b = PortalSection::factory()->create(['sort' => 2]);
    $a = PortalSection::factory()->create(['sort' => 1]);
    $c = PortalSection::factory()->create(['sort' => 2]);
    PortalSection::factory()->create(['sort' => 0, 'is_active' => false]);

    expect(PortalSection::active()->ordered()->pluck('id')->all())->toBe([$a->id, $b->id, $c->id]);
});
