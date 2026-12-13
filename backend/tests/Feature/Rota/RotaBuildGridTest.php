<?php

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Livewire\Livewire;

function buildMember(PortalSection $section, PortalRole $role = PortalRole::Member, array $tags = []): User
{
    $user = User::factory()->create();
    $user->portalSections()->attach($section, ['role' => $role->value, 'tags' => $tags]);

    return $user;
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->admin = buildMember($this->section, PortalRole::Admin);
    $this->date = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->addDays(7)->format('Y-m-d')]);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Lead', 'sort' => 1, 'suggested_tags' => ['vocals']]);
    $this->grid = fn (?User $user = null) => Livewire::actingAs($user ?? $this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id]);
});

it('assigns and unassigns through the component', function () {
    $person = buildMember($this->section);
    $grid = ($this->grid)();

    $grid->call('assign', $this->date->id, $this->role->id, $person->id);
    expect(RotaAssignment::count())->toBe(1);

    $grid->call('unassign', $this->date->id, $this->role->id, $person->id);
    expect(RotaAssignment::count())->toBe(0);
});

it('does not error when the same person is assigned twice', function () {
    $person = buildMember($this->section);
    $grid = ($this->grid)();

    $grid->call('assign', $this->date->id, $this->role->id, $person->id)
        ->call('assign', $this->date->id, $this->role->id, $person->id)
        ->assertOk();

    expect(RotaAssignment::count())->toBe(1);
});

it('orders picker options as candidates does and labels unavailable members', function () {
    $zed = buildMember($this->section, tags: ['vocals']);
    $zed->update(['first_name' => 'Zed', 'last_name' => 'Last']);
    $amy = buildMember($this->section);
    $amy->update(['first_name' => 'Amy', 'last_name' => 'First']);
    $bob = buildMember($this->section);
    $bob->update(['first_name' => 'Bob', 'last_name' => 'Busy']);
    Answer::create(['rota_date_id' => $this->date->id, 'user_id' => $bob->id, 'status' => AvailabilityStatus::Unavailable]);

    ($this->grid)()
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSeeInOrder(['Zed', 'Amy', 'Bob'])
        ->assertSee('Unavailable');
});

it('refuses to change a past row without an error', function () {
    $past = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->subDays(3)->format('Y-m-d')]);
    $person = buildMember($this->section);

    ($this->grid)()->call('assign', $past->id, $this->role->id, $person->id)->assertOk();

    expect(RotaAssignment::count())->toBe(0);
});

it('adds, renames and removes roles', function () {
    $grid = ($this->grid)();

    $grid->set('newRoleName', 'Drums')->set('newRoleTags', 'Drums, percussion')->call('addRole');
    $drums = $this->rota->roles()->where('name', 'Drums')->first();
    expect($drums->suggested_tags)->toBe(['drums', 'percussion']);

    $grid->set('roleNames.'.$drums->id, 'Kit')->set('roleTags.'.$drums->id, 'kit')->call('saveRole', $drums->id);
    expect($drums->fresh()->name)->toBe('Kit')->and($drums->fresh()->suggested_tags)->toBe(['kit']);

    $grid->call('moveRole', $drums->id, -1);
    expect($drums->fresh()->sort)->toBeLessThan($this->role->fresh()->sort);

    $grid->call('removeRole', $drums->id);
    expect($this->rota->roles()->count())->toBe(1);
});

it('cannot touch a role of another rota', function () {
    $other = RotaRole::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['name' => 'Other']);

    ($this->grid)()->call('removeRole', $other->id)->assertNotFound();

    expect(RotaRole::count())->toBe(2);
});

it('shows a people column when there are no roles and a roleless column when needed', function () {
    $person = buildMember($this->section);
    $this->role->delete();

    ($this->grid)()->assertSee('People')->assertDontSee('People (no role)');

    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Lead']);
    RotaAssignment::create(['rota_date_id' => $this->date->id, 'user_id' => $person->id, 'rota_role_id' => null]);

    ($this->grid)()->assertSee('People (no role)');
});

it('polls', function () {
    ($this->grid)()->assertSeeHtml('wire:poll.5s.visible');
});

it('is closed to members and non-members', function () {
    $this->rota->update(['status' => 'published']);
    $member = buildMember($this->section);
    Livewire::actingAs($member)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->assertForbidden();

    $outsider = User::factory()->create();
    Livewire::actingAs($outsider)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->assertNotFound();
});

it('shows the build tab to managers only', function () {
    Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->call('selectTab', 'build')->assertSet('tab', 'build');

    $member = buildMember($this->section);
    $this->rota->update(['status' => 'published']);
    Livewire::actingAs($member)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->call('selectTab', 'build')->assertSet('tab', 'availability');
});

it('keeps the picker open across a poll and renders candidates only for the open cell', function () {
    $zed = buildMember($this->section);
    $zed->update(['first_name' => 'Zed', 'last_name' => 'Opt']);
    $second = RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);

    $grid = ($this->grid)()
        ->assertDontSee('Zed Opt')
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSee('Zed Opt')
        ->call('$refresh')
        ->assertSee('Zed Opt');

    expect(substr_count($grid->html(), 'Zed Opt'))->toBe(1);

    $grid->call('assign', $this->date->id, $this->role->id, $zed->id)->assertSet('openCell', null);
    $grid->call('openPicker', $this->date->id.':'.$second->id)->call('closePicker')->assertSet('openCell', null);
});

it('refuses to open a past or foreign picker cell', function () {
    $past = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->subDays(2)->format('Y-m-d')]);
    $otherDate = RotaDate::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['date' => PortalTime::today()->addDays(3)->format('Y-m-d')]);

    ($this->grid)()
        ->call('openPicker', $past->id.':'.$this->role->id)->assertSet('openCell', null)
        ->call('openPicker', $otherDate->id.':'.$this->role->id)->assertSet('openCell', null)
        ->call('openPicker', $this->date->id.':999999')->assertSet('openCell', null);
});

it('renders no picker and no remove button on a past row', function () {
    $past = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->subDays(2)->format('Y-m-d')]);
    $person = buildMember($this->section);
    RotaAssignment::create(['rota_date_id' => $past->id, 'user_id' => $person->id, 'rota_role_id' => $this->role->id]);
    $this->date->delete();

    ($this->grid)()
        ->assertSee($person->name)
        ->assertDontSee('+ Add')
        ->assertDontSeeHtml('wire:click="unassign');
});

it('refuses a non-member or a date from another rota', function () {
    $outsider = User::factory()->create();
    $otherDate = RotaDate::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['date' => PortalTime::today()->addDays(3)->format('Y-m-d')]);

    ($this->grid)()->call('assign', $this->date->id, $this->role->id, $outsider->id)->assertOk();
    expect(RotaAssignment::count())->toBe(0);

    ($this->grid)()->call('assign', $otherDate->id, $this->role->id, $this->admin->id)->assertNotFound();
    expect(RotaAssignment::count())->toBe(0);
});

it('offers no add picker on the roleless column when roles exist', function () {
    $person = buildMember($this->section);
    RotaAssignment::create(['rota_date_id' => $this->date->id, 'user_id' => $person->id, 'rota_role_id' => null]);

    $grid = ($this->grid)()->assertSee('People (no role)')->assertSeeHtml('wire:click="unassign('.$this->date->id.', null');
    expect(substr_count($grid->html(), 'openPicker('))->toBe(1);
    $grid->call('openPicker', $this->date->id.':none')->assertSet('openCell', null);
});

it('resyncs the roles editor from the database but keeps locally edited names', function () {
    $other = RotaRole::factory()->for($this->rota)->create(['name' => 'Keys', 'sort' => 2, 'suggested_tags' => []]);
    $grid = ($this->grid)();

    $grid->set('roleNames.'.$this->role->id, 'My edit');
    $this->role->update(['name' => 'Changed elsewhere']);
    $other->update(['name' => 'Piano']);
    $added = RotaRole::factory()->for($this->rota)->create(['name' => 'Added', 'sort' => 3]);

    $grid->call('$refresh')
        ->assertSet('roleNames.'.$this->role->id, 'My edit')
        ->assertSet('roleNames.'.$other->id, 'Piano')
        ->assertSet('roleNames.'.$added->id, 'Added');

    $other->delete();
    $grid->call('$refresh');
    expect($grid->get('roleNames'))->not->toHaveKey($other->id);

    $grid->call('saveRole', $this->role->id)->assertSet('roleNames.'.$this->role->id, 'My edit');
    expect($this->role->fresh()->name)->toBe('My edit');
});
