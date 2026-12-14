<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionMembersPage;
use App\Filament\Resources\PortalSections\Pages\EditPortalSection;
use App\Filament\Resources\PortalSections\RelationManagers\MembersRelationManager;
use App\Filament\Support\SectionMemberFields;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\Sections\SectionMembers;
use App\Portal\Tags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

function tagsMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function tagsOf(PortalSection $section, User $user): array
{
    return $section->members()->whereKey($user->person_id)->first()->pivot->tags;
}

it('normalises tags on setTags and stores them', function () {
    $section = PortalSection::factory()->create();
    $member = tagsMember($section);

    $result = app(SectionMembers::class)->setTags($section, $member->person, [' Keys', 'keys', 'Vocals ', '']);

    expect($result)->toBe(['keys', 'vocals']);
    expect(tagsOf($section, $member))->toBe(['keys', 'vocals']);
});

it('lets a portal admin edit tags and shows them in the table', function () {
    Filament::setCurrentPanel('portal');
    $section = PortalSection::factory()->create();
    $admin = tagsMember($section, PortalRole::Admin);
    $member = tagsMember($section);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
        ->callTableAction('editTags', $member->person, data: ['tags' => ['Keys', 'keys', 'Vocals']])
        ->assertHasNoTableActionErrors()
        ->assertSee('vocals');

    expect(tagsOf($section, $member))->toBe(['keys', 'vocals']);
});

it('refuses an ordinary member the members page and so the tags action', function () {
    Filament::setCurrentPanel('portal');
    $section = PortalSection::factory()->create();
    $ordinary = tagsMember($section);
    $other = tagsMember($section);
    $this->actingAs($ordinary);

    $refused = null;
    try {
        Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
            ->callTableAction('editTags', $other->person, data: ['tags' => ['keys']]);
    } catch (Throwable $e) {
        $refused = $e;
    }

    expect($refused)->not->toBeNull();
    expect(tagsOf($section, $other))->toBe([]);
});

it('lets an admin with Update edit tags and shows them in admin', function () {
    Filament::setCurrentPanel('admin');
    $role = Role::firstOrCreate(['name' => 'tags-editor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'Update:PortalSection', 'guard_name' => 'web']));
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'ViewAny:PortalSection', 'guard_name' => 'web']));
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View:PortalSection', 'guard_name' => 'web']));
    $this->actingAs(User::factory()->create()->assignRole($role));
    $section = PortalSection::factory()->create();
    $member = tagsMember($section);

    Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class])
        ->callTableAction('editTags', $member->person, data: ['tags' => ['Drums ']])
        ->assertHasNoTableActionErrors()
        ->assertSee('drums');

    expect(tagsOf($section, $member))->toBe(['drums']);
});

it('hides the tags action in admin without Update', function () {
    Filament::setCurrentPanel('admin');
    $role = Role::firstOrCreate(['name' => 'tags-viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View:PortalSection', 'guard_name' => 'web']));
    $this->actingAs(User::factory()->create()->assignRole($role));
    $section = PortalSection::factory()->create();
    $member = tagsMember($section);

    $refused = null;
    try {
        Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class])
            ->callTableAction('editTags', $member->person, data: ['tags' => ['x']]);
    } catch (Throwable $e) {
        $refused = $e;
    }

    expect($refused)->not->toBeNull();
    expect(tagsOf($section, $member))->toBe([]);
});

it('suggests the distinct sorted union of member tags and role tags for that section only', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $a = tagsMember($section);
    $b = tagsMember($section);
    $section->members()->updateExistingPivot($a->person_id, ['tags' => ['Keys', 'vocals']]);
    $section->members()->updateExistingPivot($b->person_id, ['tags' => ['keys', 'sound']]);
    $outsider = tagsMember($other);
    $other->members()->updateExistingPivot($outsider->person_id, ['tags' => ['secret']]);
    RotaRole::factory()->for(Rota::factory()->for($section, 'section'))->create(['suggested_tags' => ['drums', 'Vocals']]);
    RotaRole::factory()->for(Rota::factory()->for($other, 'section'))->create(['suggested_tags' => ['hidden']]);

    expect(Tags::suggestionsFor($section))->toBe(['drums', 'keys', 'sound', 'vocals']);
});

it('offers section suggestions on the portal Edit tags field', function () {
    Filament::setCurrentPanel('portal');
    $section = PortalSection::factory()->create();
    $admin = tagsMember($section, PortalRole::Admin);
    $member = tagsMember($section);
    $section->members()->updateExistingPivot($member->person_id, ['tags' => ['keys']]);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
        ->mountTableAction('editTags', $member->person)
        ->assertSeeHtml('keys');
    expect(SectionMemberFields::tagsInput($section)->getSuggestions())->toBe(['keys']);
});

it('sorts suggestions as plain strings', function () {
    $section = PortalSection::factory()->create();
    $member = tagsMember($section);
    $section->members()->updateExistingPivot($member->person_id, ['tags' => ['9', '10', 'b', 'a']]);

    expect(Tags::suggestionsFor($section))->toBe(['10', '9', 'a', 'b']);
});
