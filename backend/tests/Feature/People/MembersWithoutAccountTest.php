<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionMembersPage;
use App\Filament\Resources\PortalSections\Pages\EditPortalSection;
use App\Filament\Resources\PortalSections\RelationManagers\MembersRelationManager;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Notifications\PortalInviteNotification;
use App\Portal\People\People;
use App\Portal\Sections\InviteResult;
use App\Portal\Sections\SectionMembers;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->admin = User::factory()->create();
    Members::add($this->section, $this->admin, PortalRole::Admin);
    $this->members = app(SectionMembers::class);
});

it('adds a member without an account', function () {
    $users = User::count();

    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', 'gran@example.com', '0123', $this->admin);

    expect($person->exists)->toBeTrue()
        ->and($person->hasAccount())->toBeFalse()
        ->and($person->email)->toBe('gran@example.com')
        ->and($person->phone)->toBe('0123')
        ->and($person->created_by)->toBe($this->admin->id)
        ->and($this->section->members()->whereKey($person->id)->exists())->toBeTrue()
        ->and(User::count())->toBe($users);
});

it('reuses an account-less person with the same email', function () {
    $existing = Person::factory()->create(['email' => 'gran@example.com']);

    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', 'Gran@Example.com', null, $this->admin);

    expect($person->id)->toBe($existing->id)
        ->and(Person::count())->toBe(2)
        ->and($this->section->members()->whereKey($existing->id)->exists())->toBeTrue();
});

it('refuses an email that belongs to a user', function () {
    User::factory()->create(['email' => 'ana@example.com']);

    expect(fn () => $this->members->addWithoutAccount($this->section, 'Ana', 'X', 'ANA@example.com', null, $this->admin))
        ->toThrow(InvalidArgumentException::class, 'That email belongs to someone already. Invite them instead.');
});

it('links a new account to the existing person when inviting them', function () {
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', null, null, $this->admin);

    $result = $this->members->inviteExisting($this->section, $person, 'gran@example.com', $this->admin);

    $user = User::where('email', 'gran@example.com')->firstOrFail();
    expect($user->person_id)->toBe($person->id)
        ->and($person->fresh()->user->id)->toBe($user->id)
        ->and($this->members->isPendingMember($person->fresh()))->toBeTrue()
        ->and(Person::count())->toBe(2)
        ->and($result)->toBe(InviteResult::Invited);
    Notification::assertSentTo($user, PortalInviteNotification::class);
});

it('invite with an account-less person email links rather than duplicates', function () {
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', 'gran@example.com', null, $this->admin);

    $this->members->invite($this->section, 'gran@example.com', 'Gran', 'Smith', PortalRole::Member, $this->admin);

    $user = User::where('email', 'gran@example.com')->firstOrFail();
    expect($user->person_id)->toBe($person->id)
        ->and(Person::count())->toBe(2)
        ->and($this->section->members()->count())->toBe(2);
});

it('cannot make an account-less person a Portal Admin', function () {
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', null, null, $this->admin);

    expect(fn () => $this->members->changeRole($this->section, $person, PortalRole::Admin, $this->admin))
        ->toThrow(InvalidArgumentException::class, 'Only people with an account can be Portal Admins.');
});

it('removing the last section deletes an orphan account-less person but keeps one with an account', function () {
    $orphan = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', null, null, $this->admin);
    $member = Members::add($this->section, User::factory()->create());

    $this->members->remove($this->section, $orphan, $this->admin);
    $this->members->remove($this->section, $member, $this->admin);

    expect(Person::find($orphan->id))->toBeNull()
        ->and(Person::find($member->id))->not->toBeNull();
});

it('keeps an account-less person who is still in another section', function () {
    $other = PortalSection::factory()->create();
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', null, null, $this->admin);
    $other->members()->attach($person, ['role' => PortalRole::Member->value]);

    $this->members->remove($this->section, $person, $this->admin);

    expect(Person::find($person->id))->not->toBeNull();
});

it('prunes only people with no sections and no account', function () {
    $loose = Person::factory()->create();
    $kept = Person::factory()->create();
    $this->section->members()->attach($kept, ['role' => PortalRole::Member->value]);

    app(People::class)->pruneOrphan($loose);
    app(People::class)->pruneOrphan($kept);

    expect(Person::find($loose->id))->toBeNull()
        ->and(Person::find($kept->id))->not->toBeNull();
});

it('lets a portal admin add someone without an account from the members page', function () {
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $this->section->slug])
        ->callTableAction('addWithoutAccount', data: [
            'first_name' => 'Gran', 'last_name' => 'Smith', 'email' => null, 'phone' => '0123',
        ])
        ->assertHasNoTableActionErrors();

    expect(Person::where('first_name', 'Gran')->firstOrFail()->sections()->whereKey($this->section->id)->exists())->toBeTrue();
});

it('shows No account and an Invite row action, and invites from the members page', function () {
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->admin);
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', null, null, $this->admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $this->section->slug])
        ->assertSee('No account')
        ->assertTableActionVisible('inviteExisting', $person)
        ->assertTableActionHidden('inviteExisting', $this->admin->person)
        ->callTableAction('inviteExisting', $person, data: ['email' => 'gran@example.com'])
        ->assertHasNoTableActionErrors();

    expect(User::where('email', 'gran@example.com')->value('person_id'))->toBe($person->id);
});

it('does not give an ordinary member the add without account action', function () {
    Filament::setCurrentPanel('portal');
    $member = User::factory()->create();
    Members::add($this->section, $member);
    $this->actingAs($member);

    Livewire::test(SectionMembersPage::class, ['slug' => $this->section->slug])->assertNotFound();

    expect(Person::where('first_name', 'Gran')->exists())->toBeFalse();
});

it('adds someone without an account from the admin relation manager', function () {
    Filament::setCurrentPanel('admin');
    $role = Role::firstOrCreate(['name' => 'section-editor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'Update:PortalSection', 'guard_name' => 'web']));
    $this->actingAs(User::factory()->create()->assignRole($role));

    Livewire::test(MembersRelationManager::class, ['ownerRecord' => $this->section, 'pageClass' => EditPortalSection::class])
        ->callTableAction('addWithoutAccount', data: ['first_name' => 'Gran', 'last_name' => 'Smith'])
        ->assertHasNoTableActionErrors();

    expect(Person::where('first_name', 'Gran')->firstOrFail()->sections()->whereKey($this->section->id)->exists())->toBeTrue();
});

it('leaves an existing membership untouched when re-adding the same account-less person', function () {
    $person = $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', 'gran@example.com', null, $this->admin);
    $this->section->members()->updateExistingPivot($person->id, ['role' => PortalRole::Admin->value, 'invited_by' => null]);

    $this->members->addWithoutAccount($this->section, 'Gran', 'Smith', 'gran@example.com', null, $this->admin);

    $pivot = $this->section->members()->whereKey($person->id)->first()->pivot;
    expect($pivot->role)->toBe(PortalRole::Admin)
        ->and($pivot->invited_by)->toBeNull();
});

it('refuses to invite a person who is not in the section', function () {
    $person = Person::factory()->create();

    expect(fn () => $this->members->inviteExisting($this->section, $person, 'x@example.com', $this->admin))
        ->toThrow(InvalidArgumentException::class);
    expect(User::where('email', 'x@example.com')->exists())->toBeFalse();
});
