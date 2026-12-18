<?php

namespace Tests\Feature\Rota\MobileLayoutTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\CalendarManager;
use App\Filament\Portal\Pages\RotaPage;
use App\Filament\Portal\Pages\SectionMembersPage;
use App\Livewire\Portal\RotaAvailabilityTable;
use App\Livewire\Portal\RotaBuildGrid;
use App\Livewire\Portal\RotaMonthGrid;
use App\Livewire\Portal\RotaReview;
use App\Models\CalendarEntry;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\Rotas\RotaAvailability;
use Carbon\Carbon;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

/*
 * Structural hooks the mobile CSS relies on (portal.css, max-width 640px). Presentation only: behaviour and
 * authorisation are covered by the feature tests next to each component.
 */

function mobileMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['availability_open' => true]);
    $this->admin = mobileMember($this->section, PortalRole::Admin);
    $this->entry = CalendarEntry::factory()->create(['date' => '2026-12-10', 'title' => 'Carol service']);
    $this->entry->sections()->attach($this->section->id);
    Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('toggleEntry', $this->entry->id);
    $this->date = $this->rota->dates()->firstOrFail();
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Lead', 'sort' => 1]);
});

afterEach(fn () => Carbon::setTestNow());

it('marks month days that carry entries and names the weekday for the stacked list', function (string $mode) {
    $html = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => $mode])->html();

    expect($html)->toMatch('/class="portal-month__day[^"]*has-items[^"]*"[^>]*wire:key="day-2026-12-10"/')
        ->and($html)->toContain('<span class="portal-month__wday">Thu</span>')
        ->and(substr_count($html, 'has-items'))->toBe(1);
})->with(['dates', 'availability']);

it('keeps the lock reason as text, not just a tooltip', function () {
    $this->rota->update(['availability_open' => false]);

    $html = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])->html();

    expect($html)->toContain('<span class="portal-month__lock-text">Collection closed</span>');
});

it('opens the review on Agenda on narrow screens and hides its Calendar tab there', function () {
    $html = Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $this->rota->id])->html();

    expect($html)->toContain("matchMedia('(max-width: 640px)')")
        ->and($html)->toContain('portal-rota-tabs__tab--calendar');
});

it('writes the warning text out next to the icon on every screen', function () {
    $html = Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $this->rota->id])
        ->call('setView', 'agenda')->html();

    expect($html)->toContain('<span class="portal-review__warn-text">No one on Lead</span>');
});

it('gives build grid controls their own tap-target classes and a grip-only drag handle', function () {
    $person = mobileMember($this->section);
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $person->person_id]);

    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->html();

    expect($html)->toContain('class="portal-build__remove"')
        ->and($html)->toContain('class="portal-build__date"')
        ->and($html)->toContain('<span class="portal-build__grip" x-sortable-handle')
        ->and($html)->not->toMatch('/<th[^>]*x-sortable-handle/');
});

it('does not autofocus the picker search on touch screens', function () {
    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)->html();

    expect($html)->not->toContain(' autofocus ')
        ->and($html)->toContain('if (! navigator.maxTouchPoints)');
});

it('labels the public-link marker in text for touch screens', function () {
    $guest = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina']));
    app(RotaAvailability::class)->set($this->date, $guest, AvailabilityStatus::Available, 'public_link');

    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)->html();

    expect($html)->toContain('<span class="portal-build__public-text" aria-hidden="true">Public link</span>');
});

it('lists answers by date as stacked rows with the counts in words', function () {
    mobileMember($this->section);

    $html = Livewire::actingAs($this->admin)->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])->html();

    expect($html)->toContain('<ul class="portal-answers__dates">')
        ->and($html)->toContain('<p class="portal-answers__counts">')
        ->and($html)->toContain('2 no answer');
});

it('re-keys the step bar per step so the current step scrolls into view', function () {
    $html = Livewire::actingAs($this->admin)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('tab', 'build')->html();

    expect($html)->toContain('wire:key="rota-steps-build"')
        ->and($html)->toContain('scrollIntoView');
});

it('groups the member row actions and hides secondary member columns on phones', function () {
    $page = Livewire::actingAs($this->admin)->test(SectionMembersPage::class, ['slug' => $this->section->slug]);
    $table = $page->instance()->getTable();

    expect($table->getRecordActions())->toHaveCount(1)
        ->and($table->getRecordActions()[0])->toBeInstanceOf(ActionGroup::class)
        ->and($table->getColumn('email')->getVisibleFrom())->toBe('md')
        ->and($table->getColumn('pivot.tags')->getVisibleFrom())->toBe('md')
        ->and($table->getColumn('pivot.created_at')->getVisibleFrom())->toBe('lg');
});

it('hides secondary calendar manager columns on phones', function () {
    $role = Role::firstOrCreate(['name' => 'calendar-manager', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));
    $holder = User::factory()->create()->assignRole($role);

    $table = Livewire::actingAs($holder)->test(CalendarManager::class)->instance()->getTable();

    foreach (['venue', 'type', 'teams', 'calendar_series_id'] as $column) {
        expect($table->getColumn($column)->getVisibleFrom())->toBe('md');
    }
});
