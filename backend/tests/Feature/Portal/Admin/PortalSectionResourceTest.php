<?php

use App\Enums\PortalRole;
use App\Filament\Resources\PortalSections\Pages\CreatePortalSection;
use App\Filament\Resources\PortalSections\Pages\EditPortalSection;
use App\Filament\Resources\PortalSections\Pages\ListPortalSections;
use App\Filament\Resources\PortalSections\PortalSectionResource;
use App\Filament\Resources\PortalSections\RelationManagers\MembersRelationManager;
use App\Models\PortalSection;
use App\Models\User;
use App\Notifications\PortalInviteNotification;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->superAdminRole = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $this->editorRole = Role::create(['name' => 'editor']);
    $this->admin = User::factory()->create()->assignRole($this->superAdminRole);
});

function addMember(PortalSection $section, PortalRole $role = PortalRole::Member, array $attrs = []): User
{
    $user = User::factory()->create($attrs);
    Members::add($section, $user, $role);

    return $user;
}

it('lets a super admin create a section and fills the slug from the name', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreatePortalSection::class)
        ->fillForm(['name' => 'Youth Group'])
        ->assertFormSet(['slug' => 'youth-group'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(PortalSection::where('slug', 'youth-group')->exists())->toBeTrue();
});

it('rejects a duplicate slug', function () {
    PortalSection::factory()->create(['slug' => 'youth']);
    $this->actingAs($this->admin);

    Livewire::test(CreatePortalSection::class)
        ->fillForm(['name' => 'Another', 'slug' => 'youth'])
        ->call('create')
        ->assertHasFormErrors(['slug']);
});

it('forbids the list to a role without ViewAny:PortalSection', function () {
    $this->actingAs(User::factory()->create()->assignRole($this->editorRole));

    $this->get(PortalSectionResource::getUrl())->assertForbidden();
});

it('lists sections for a super admin', function () {
    $sections = PortalSection::factory()->count(2)->create();
    $this->actingAs($this->admin);

    Livewire::test(ListPortalSections::class)->assertCanSeeTableRecords($sections);
});

it('invites a new person through the relation manager', function () {
    Notification::fake();
    $section = PortalSection::factory()->create();
    $this->actingAs($this->admin);

    Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class])
        ->callTableAction('invite', data: [
            'email' => 'new@example.com',
            'first_name' => 'New',
            'last_name' => 'Person',
            'role' => PortalRole::Admin->value,
        ])
        ->assertHasNoTableActionErrors();

    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->portalRoleIn($section))->toBe(PortalRole::Admin);
    Notification::assertSentTo($user, PortalInviteNotification::class);
});

it('changes a role and removes the last admin from admin', function () {
    $section = PortalSection::factory()->create();
    $lone = addMember($section, PortalRole::Admin);
    $this->actingAs($lone->assignRole($this->superAdminRole));

    $test = Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class]);

    $test->callTableAction('changeRole', $lone->person, data: ['role' => PortalRole::Member->value])
        ->assertHasNoTableActionErrors();
    expect($lone->portalRoleIn($section))->toBe(PortalRole::Member);

    $section->members()->updateExistingPivot($lone->person_id, ['role' => PortalRole::Admin->value]);
    $test->callTableAction('remove', $lone->person);
    expect($section->members()->count())->toBe(0);
});

it('hides resend for a member who has signed in and shows it while pending', function () {
    $section = PortalSection::factory()->create();
    $joined = addMember($section, PortalRole::Member, ['last_login_at' => now()]);
    $pending = addMember($section, PortalRole::Member, ['last_login_at' => null, 'password' => null]);
    $this->actingAs($this->admin);

    Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class])
        ->assertTableActionHidden('resendInvite', $joined->person)
        ->assertTableActionVisible('resendInvite', $pending->person);
});

it('allows reordering only with Reorder:PortalSection', function () {
    $with = User::factory()->create()->assignRole(Role::create(['name' => 'sorter'])->givePermissionTo(
        Permission::firstOrCreate(['name' => 'ViewAny:PortalSection', 'guard_name' => 'web']),
        Permission::firstOrCreate(['name' => 'Reorder:PortalSection', 'guard_name' => 'web']),
    ));
    $without = User::factory()->create()->assignRole(Role::create(['name' => 'viewer'])->givePermissionTo(
        Permission::firstOrCreate(['name' => 'ViewAny:PortalSection', 'guard_name' => 'web']),
    ));

    $this->actingAs($with);
    Livewire::test(ListPortalSections::class)->assertSuccessful();
    expect($with->can('reorder', PortalSection::class))->toBeTrue();

    $this->actingAs($without);
    expect($without->can('reorder', PortalSection::class))->toBeFalse();
});

it('refuses member management to a role without Update:PortalSection', function () {
    Notification::fake();
    $section = PortalSection::factory()->create();
    $member = addMember($section, PortalRole::Member, ['last_login_at' => null, 'password' => null]);
    $role = Role::create(['name' => 'section-manager'])->givePermissionTo(
        Permission::firstOrCreate(['name' => 'ViewAny:PortalSection', 'guard_name' => 'web']),
        Permission::firstOrCreate(['name' => 'View:PortalSection', 'guard_name' => 'web']),
        Permission::firstOrCreate(['name' => 'Update:PortalSection', 'guard_name' => 'web']),
    );
    $user = User::factory()->create()->assignRole($role);
    $this->actingAs($user);

    $test = Livewire::test(MembersRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class]);

    $role->revokePermissionTo('Update:PortalSection');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->unsetRelation('roles')->unsetRelation('permissions');

    $attempt = function (callable $call) use ($test): void {
        try {
            $call($test);
        } catch (Throwable) {
        }
    };

    $attempt(fn ($t) => $t->callTableAction('invite', data: ['email' => 'x@example.com', 'first_name' => 'X', 'last_name' => 'Y', 'role' => PortalRole::Member->value]));
    $attempt(fn ($t) => $t->callTableAction('changeRole', $member->person, data: ['role' => PortalRole::Admin->value]));
    $attempt(fn ($t) => $t->callTableAction('resendInvite', $member->person));
    $attempt(fn ($t) => $t->callTableAction('remove', $member->person));

    expect(User::where('email', 'x@example.com')->exists())->toBeFalse()
        ->and($member->portalRoleIn($section))->toBe(PortalRole::Member)
        ->and($section->members()->count())->toBe(1);
    Notification::assertNothingSent();

    expect(MembersRelationManager::canViewForRecord($section, 'edit'))->toBeFalse();
});
