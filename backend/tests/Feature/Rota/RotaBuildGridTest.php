<?php

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\Members;

function buildMember(PortalSection $section, PortalRole $role = PortalRole::Member, array $tags = []): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role, $tags);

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

    $grid->call('assign', $this->date->id, $this->role->id, $person->person_id);
    expect(RotaAssignment::count())->toBe(1);

    $grid->call('unassign', $this->date->id, $this->role->id, $person->person_id);
    expect(RotaAssignment::count())->toBe(0);
});

it('does not error when the same person is assigned twice', function () {
    $person = buildMember($this->section);
    $grid = ($this->grid)();

    $grid->call('assign', $this->date->id, $this->role->id, $person->person_id)
        ->call('assign', $this->date->id, $this->role->id, $person->person_id)
        ->assertOk();

    expect(RotaAssignment::count())->toBe(1);
});

it('opens the picker as a pop-up with suggested and everyone-else groups, alphabetical', function () {
    $zed = buildMember($this->section, tags: ['vocals']);
    $zed->person->update(['first_name' => 'Zed', 'last_name' => 'Last']);
    $mia = buildMember($this->section, tags: ['vocals', 'keys']);
    $mia->person->update(['first_name' => 'Mia', 'last_name' => 'Fit']);
    $amy = buildMember($this->section);
    $amy->person->update(['first_name' => 'Amy', 'last_name' => 'First']);
    $bob = buildMember($this->section);
    $bob->person->update(['first_name' => 'Bob', 'last_name' => 'Busy']);
    Answer::create(['rota_date_id' => $this->date->id, 'person_id' => $bob->person_id, 'status' => AvailabilityStatus::Unavailable]);

    $grid = ($this->grid)()
        ->assertDontSeeHtml('portal-build__modal')
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSeeHtml('portal-build__modal')
        ->assertSeeInOrder(['Lead', 'Suggested for Lead (vocals)', 'Mia Fit', 'Zed Last', 'Everyone else', 'Amy First', 'Bob Busy'])
        ->assertSee('⚠ Unavailable')
        ->assertDontSee('match');

    $html = $grid->html();
    $suggested = substr($html, strpos($html, 'Suggested for'), strpos($html, 'Everyone else') - strpos($html, 'Suggested for'));
    expect($suggested)->not->toContain('Amy First')->not->toContain('Bob Busy');
});

it('renders the picker outside the table and shows a single list for a role without tags', function () {
    $plain = RotaRole::factory()->for($this->rota)->create(['name' => 'Plain', 'sort' => 2, 'suggested_tags' => []]);
    $zed = buildMember($this->section);
    $zed->person->update(['first_name' => 'Zed', 'last_name' => 'Z']);
    $amy = buildMember($this->section);
    $amy->person->update(['first_name' => 'Amy', 'last_name' => 'A']);

    $grid = ($this->grid)()->call('openPicker', $this->date->id.':'.$plain->id)
        ->assertDontSee('Suggested for')
        ->assertDontSee('Everyone else')
        ->assertSeeInOrder(['Amy A', 'Zed Z']);

    $html = $grid->html();
    expect(strpos($html, 'portal-build__modal'))->toBeGreaterThan(strpos($html, '</table>'));
});

it('reorders role columns by id and ignores foreign ids', function () {
    $second = RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);
    $foreign = RotaRole::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['sort' => 1]);

    ($this->grid)()->call('reorderRoleColumns', [$second->id, 0, $foreign->id, $this->role->id])->assertOk();

    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$second->id, $this->role->id])
        ->and($foreign->fresh()->sort)->toBe(1);
});

it('refuses column reordering from non-managers and has no up/down buttons', function () {
    $second = RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);
    $this->rota->update(['status' => 'published']);
    $member = buildMember($this->section);

    Livewire::actingAs($member)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->assertForbidden();
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$this->role->id, $second->id]);

    ($this->grid)()->assertDontSeeHtml('wire:click="moveRole')->assertDontSeeHtml('Move up')
        ->call('reorderRoleColumns', [$second->id, $this->role->id]);
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$second->id, $this->role->id]);
});

it('makes role headers draggable but not the date or roleless columns', function () {
    $person = buildMember($this->section);
    RotaAssignment::create(['rota_date_id' => $this->date->id, 'person_id' => $person->person_id, 'rota_role_id' => null]);

    $html = ($this->grid)()->html();

    expect($html)->toContain('x-sortable-item="'.$this->role->id.'"')
        ->and(substr_count($html, 'x-sortable-item='))->toBe(1);
});

it('refuses to change a past row without an error', function () {
    $past = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->subDays(3)->format('Y-m-d')]);
    $person = buildMember($this->section);

    ($this->grid)()->call('assign', $past->id, $this->role->id, $person->person_id)->assertOk();

    expect(RotaAssignment::count())->toBe(0);
});

it('adds, renames and removes roles', function () {
    $grid = ($this->grid)();

    $grid->set('newRoleName', 'Drums')->set('newRoleTags', ['Drums', 'percussion'])->call('addRole');
    $drums = $this->rota->roles()->where('name', 'Drums')->first();
    expect($drums->suggested_tags)->toBe(['drums', 'percussion']);

    $grid->call('editRole', $drums->id)->set('roleNames.'.$drums->id, 'Kit')->set('roleTags.'.$drums->id, ['kit'])->call('saveRole', $drums->id);
    expect($drums->fresh()->name)->toBe('Kit')->and($drums->fresh()->suggested_tags)->toBe(['kit']);

    $grid->call('removeRole', $drums->id);
    expect($this->rota->roles()->count())->toBe(1);
});

it('prefills new role tags from the role name via the client and normalises server-side', function () {
    ($this->grid)()->assertSeeHtml('$wire.newRoleTags = v === ')->assertSeeHtml('wire:model="newRoleTags"')->assertSeeHtml('portal-tag-input');

    ($this->grid)()->set('newRoleName', 'Drummer')->set('newRoleTags', ['Drummer'])->call('addRole');
    expect($this->rota->roles()->where('name', 'Drummer')->first()->suggested_tags)->toBe(['drummer']);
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
    RotaAssignment::create(['rota_date_id' => $this->date->id, 'person_id' => $person->person_id, 'rota_role_id' => null]);

    ($this->grid)()->assertSee('People (no role)');
});

it('polls with Alpine, paused while dragging or while the picker is open', function () {
    ($this->grid)()
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('x-data="{ dragging: false, t: null, init()')
        ->assertDontSeeHtml('x-init="setInterval')
        ->assertSeeHtml('clearInterval(this.t)')
        ->assertSeeHtml('destroy()')
        ->assertSeeHtml('setInterval(')
        ->assertSeeHtml('! this.dragging')
        ->assertSeeHtml('! $wire.openCell')
        ->assertSeeHtml('$wire.$refresh()')
        ->assertSeeHtml('x-on:start="dragging = true"');
});

it('teleports the picker modal to the body', function () {
    $html = ($this->grid)()->call('openPicker', $this->date->id.':'.$this->role->id)->html();

    expect($html)->toContain('x-teleport="body"')
        ->and(strpos($html, 'x-teleport="body"'))->toBeLessThan(strpos($html, 'portal-build__modal'))
        ->and($html)->toContain('x-trap.noscroll');
});

it('resets the tags prefill state after a role is added', function () {
    ($this->grid)()->assertSeeHtml('x-on:submit="tagsEdited = false"');
});

it('locks the open cell against client tampering', function () {
    ($this->grid)()->set('openCell', $this->date->id.':'.$this->role->id);
})->throws(CannotUpdateLockedPropertyException::class);

it('refuses column reordering once the user is demoted', function () {
    $second = RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);
    $grid = ($this->grid)();
    $this->admin->portalSections()->updateExistingPivot($this->section->id, ['role' => PortalRole::Member->value]);
    $this->rota->update(['status' => 'published']);

    $grid->call('reorderRoleColumns', [$second->id, $this->role->id])->assertForbidden();

    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$this->role->id, $second->id]);
});

it('keeps a full valid permutation for duplicate or partial id lists', function () {
    $b = RotaRole::factory()->for($this->rota)->create(['name' => 'B', 'sort' => 2]);
    $grid = ($this->grid)();

    $grid->call('reorderRoleColumns', [$b->id, $b->id]);
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$b->id, $this->role->id])
        ->and($this->rota->roles()->orderBy('sort')->pluck('sort')->all())->toBe([1, 2]);

    $grid->call('reorderRoleColumns', [$this->role->id]);
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$this->role->id, $b->id])
        ->and($this->rota->roles()->orderBy('sort')->pluck('sort')->all())->toBe([1, 2]);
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
        ->call('selectTab', 'build')->assertSet('tab', 'rota');
});

it('keeps the picker open across a poll and renders candidates only for the open cell', function () {
    $zed = buildMember($this->section);
    $zed->person->update(['first_name' => 'Zed', 'last_name' => 'Opt']);
    $second = RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);

    $grid = ($this->grid)()
        ->assertDontSee('Zed Opt')
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSee('Zed Opt')
        ->call('$refresh')
        ->assertSee('Zed Opt');

    expect(substr_count($grid->html(), 'Zed Opt'))->toBe(1);

    $grid->call('assign', $this->date->id, $this->role->id, $zed->person_id)->assertSet('openCell', null);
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
    RotaAssignment::create(['rota_date_id' => $past->id, 'person_id' => $person->person_id, 'rota_role_id' => $this->role->id]);
    $this->date->delete();

    ($this->grid)()
        ->assertSee($person->name)
        ->assertDontSee('+ Add')
        ->assertDontSeeHtml('wire:click="unassign');
});

it('refuses a non-member or a date from another rota', function () {
    $outsider = Person::factory()->create();
    $otherDate = RotaDate::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['date' => PortalTime::today()->addDays(3)->format('Y-m-d')]);

    ($this->grid)()->call('assign', $this->date->id, $this->role->id, $outsider->id)->assertOk();
    expect(RotaAssignment::count())->toBe(0);

    ($this->grid)()->call('assign', $otherDate->id, $this->role->id, $this->admin->person_id)->assertNotFound();
    expect(RotaAssignment::count())->toBe(0);
});

it('offers no add picker on the roleless column when roles exist', function () {
    $person = buildMember($this->section);
    RotaAssignment::create(['rota_date_id' => $this->date->id, 'person_id' => $person->person_id, 'rota_role_id' => null]);

    $grid = ($this->grid)()->assertSee('People (no role)')->assertSeeHtml('wire:click="unassign('.$this->date->id.', null');
    expect(substr_count($grid->html(), 'openPicker('))->toBe(1);
    $grid->call('openPicker', $this->date->id.':none')->assertSet('openCell', null);
});

it('resyncs the roles editor from the database but keeps locally edited names', function () {
    $other = RotaRole::factory()->for($this->rota)->create(['name' => 'Keys', 'sort' => 2, 'suggested_tags' => []]);
    $grid = ($this->grid)();

    $grid->call('editRole', $this->role->id)->set('roleNames.'.$this->role->id, 'My edit');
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

it('lets a manager toggle a date complete and back', function () {
    $grid = ($this->grid)();

    $grid->call('toggleComplete', $this->date->id);
    expect($this->date->fresh()->completed_at)->not->toBeNull();

    $grid->call('toggleComplete', $this->date->id);
    expect($this->date->fresh()->completed_at)->toBeNull();
});

it('refuses toggling complete for non-managers and past dates', function () {
    $past = RotaDate::factory()->for($this->rota)->create(['date' => PortalTime::today()->subDays(3)->format('Y-m-d')]);
    $grid = ($this->grid)();

    $grid->call('toggleComplete', $past->id);
    expect($past->fresh()->completed_at)->toBeNull();

    $this->admin->portalSections()->updateExistingPivot($this->section->id, ['role' => PortalRole::Member->value]);
    $this->rota->update(['status' => 'published']);
    $grid->call('toggleComplete', $this->date->id)->assertForbidden();
    expect($this->date->fresh()->completed_at)->toBeNull();
});

it('shows status dots with accessible labels in the mini calendar and rows', function () {
    $anchor = PortalTime::today()->addDays(7);
    $neighbour = $anchor->addDay()->month === $anchor->month ? $anchor->addDay() : $anchor->subDay();
    $partial = RotaDate::factory()->for($this->rota)->create(['date' => $neighbour->format('Y-m-d')]);
    RotaRole::factory()->for($this->rota)->create(['name' => 'Second', 'sort' => 2]);
    RotaAssignment::create(['rota_date_id' => $partial->id, 'person_id' => buildMember($this->section)->person_id, 'rota_role_id' => $this->role->id]);
    $this->date->update(['completed_at' => now()]);

    ($this->grid)()
        ->assertSeeHtml('portal-minical')
        ->assertSeeHtml('portal-dot is-complete')
        ->assertSeeHtml('portal-dot is-partial')
        ->assertSee('Complete')
        ->assertSee('Incomplete');
});

it('shows a not-started dot for an empty date', function () {
    ($this->grid)()->assertSeeHtml('portal-dot is-empty')->assertSee('Not started');
});

function headingPos(string $html, string $name): int|false
{
    return preg_match('/<h\d[^>]*>\s*'.$name.'\s*<\/h\d>/', $html, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
}

it('renders roles, calendar and rota as separate cards, roles and calendar sharing a row', function () {
    $html = ($this->grid)()->html();

    $roles = headingPos($html, 'Roles');
    $calendar = headingPos($html, 'Calendar');
    $rota = headingPos($html, 'Rota');

    expect($roles)->not->toBeFalse()
        ->and($calendar)->toBeGreaterThan($roles)
        ->and($rota)->toBeGreaterThan($calendar)
        ->and(substr_count($html, 'portal-build__top'))->toBe(1)
        ->and(strpos($html, 'portal-build__top'))->toBeLessThan($roles)
        ->and(strpos($html, '</table>'))->toBeGreaterThan($rota);
});

it('renders roles read-only by default with edit and remove buttons', function () {
    ($this->grid)()
        ->assertSet('editingRoleId', null)
        ->assertSee('Lead')
        ->assertSee('vocals')
        ->assertSeeHtml('Edit Lead')
        ->assertDontSeeHtml('wire:model="roleNames.'.$this->role->id.'"')
        ->assertDontSeeHtml('wire:model="roleTags.'.$this->role->id.'"');
});

it('opens exactly one role row for editing', function () {
    $other = RotaRole::factory()->for($this->rota)->create(['name' => 'Keys', 'sort' => 2]);

    ($this->grid)()
        ->call('editRole', $this->role->id)
        ->assertSet('editingRoleId', $this->role->id)
        ->assertSeeHtml('wire:model="roleNames.'.$this->role->id.'"')
        ->assertDontSeeHtml('wire:model="roleNames.'.$other->id.'"')
        ->call('editRole', $other->id)
        ->assertSet('editingRoleId', $other->id)
        ->assertSeeHtml('wire:model="roleNames.'.$other->id.'"')
        ->assertDontSeeHtml('wire:model="roleNames.'.$this->role->id.'"');
});

it('returns 404 when editing a foreign role', function () {
    $other = RotaRole::factory()->for(Rota::factory()->for($this->section, 'section'))->create(['name' => 'Other']);

    ($this->grid)()->call('editRole', $other->id)->assertNotFound();
});

it('returns 403 when a demoted manager edits a role', function () {
    $grid = ($this->grid)();
    $this->admin->portalSections()->updateExistingPivot($this->section->id, ['role' => PortalRole::Member->value]);
    $this->rota->update(['status' => 'published']);

    $grid->call('editRole', $this->role->id)->assertForbidden();
});

it('exits edit mode on save and persists normalised tags', function () {
    ($this->grid)()
        ->call('editRole', $this->role->id)
        ->set('roleNames.'.$this->role->id, 'Singer')
        ->set('roleTags.'.$this->role->id, [' Vocals', 'ALTO '])
        ->call('saveRole', $this->role->id)
        ->assertSet('editingRoleId', null);

    expect($this->role->fresh()->name)->toBe('Singer')->and($this->role->fresh()->suggested_tags)->toBe(['vocals', 'alto']);
});

it('keeps edit mode open when saving a blank name', function () {
    ($this->grid)()
        ->call('editRole', $this->role->id)
        ->set('roleNames.'.$this->role->id, ' ')
        ->call('saveRole', $this->role->id)
        ->assertSet('editingRoleId', $this->role->id);
});

it('discards changes on cancel', function () {
    ($this->grid)()
        ->call('editRole', $this->role->id)
        ->set('roleNames.'.$this->role->id, 'Nope')
        ->call('cancelEdit')
        ->assertSet('editingRoleId', null)
        ->assertSet('roleNames.'.$this->role->id, 'Lead')
        ->assertSet('roleTags.'.$this->role->id, ['vocals']);

    expect($this->role->fresh()->name)->toBe('Lead');
});

it('shows the empty state when there are no roles', function () {
    $this->role->delete();

    ($this->grid)()->assertSee('No roles — the rota will have a single People column.');
});

it('leaves edit mode when the edited role is removed', function () {
    ($this->grid)()->call('editRole', $this->role->id)->call('removeRole', $this->role->id)->assertSet('editingRoleId', null);
});

it('renders the edit row tags as a tag input offering section suggestions', function () {
    ($this->grid)()
        ->call('editRole', $this->role->id)
        ->assertSeeHtml('wire:model="roleTags.'.$this->role->id.'"')
        ->assertSeeHtml('portal-tag-input');
});

it('renders the tag input as an accessible combobox tied to its listbox', function () {
    $html = ($this->grid)()->html();

    expect($html)->toContain('role="combobox"')
        ->and($html)->toContain('aria-autocomplete="list"');
    preg_match('/aria-controls="([^"]+)"/', $html, $m);
    expect($m[1] ?? null)->not->toBeNull()->and($html)->toContain('id="'.$m[1].'"');
});
