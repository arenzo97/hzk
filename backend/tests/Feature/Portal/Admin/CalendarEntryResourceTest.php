<?php

namespace Tests\Feature\Portal\Admin\CalendarEntryResourceTest;

use App\Filament\Resources\CalendarEntries\CalendarEntryResource;
use App\Filament\Resources\CalendarEntries\Pages\CreateCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\EditCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\ListCalendarEntries;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    config(['portal.timezone' => 'Europe/London']);
});

function staff(string ...$permissions): User
{
    $role = Role::firstOrCreate(['name' => 'cal-'.implode('-', $permissions), 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return User::factory()->create()->assignRole($role);
}

it('lists and edits entries for Manage:CalendarEntry and is forbidden without it', function () {
    $section = PortalSection::factory()->create();
    $entry = CalendarEntry::factory()->create(['title' => 'Old']);
    $entry->sections()->attach($section->id);

    $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => 'editor', 'guard_name' => 'web'])));
    $this->get(CalendarEntryResource::getUrl())->assertForbidden();

    $this->actingAs(staff('Manage:CalendarEntry'));
    Livewire::test(ListCalendarEntries::class)->assertCanSeeTableRecords([$entry]);

    Livewire::test(EditCalendarEntry::class, ['record' => $entry->getRouteKey()])
        ->assertFormSet(['title' => 'Old', 'section_ids' => [$section->id]])
        ->fillForm(['title' => 'New title'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($entry->refresh()->title)->toBe('New title')->and($entry->sections)->toHaveCount(1);
});

it('creates an entry and a series', function () {
    $this->actingAs(staff('Manage:CalendarEntry'));
    $today = PortalTime::today()->format('Y-m-d');

    Livewire::test(CreateCalendarEntry::class)
        ->fillForm(['type' => 'event', 'repeat' => false, 'date' => $today, 'title' => 'One off'])
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateCalendarEntry::class)
        ->fillForm(['type' => 'event', 'repeat' => true, 'date' => $today, 'title' => 'Weekly', 'repeat_for' => '1y', 'freq' => 'weekly', 'interval' => 2, 'weekday' => 4])
        ->call('create')->assertHasNoFormErrors();

    expect(CalendarEntry::where('title', 'One off')->exists())->toBeTrue()
        ->and(CalendarSeries::firstWhere('title', 'Weekly')->entries()->count())->toBeGreaterThan(10);
});

it('creates a series ending after 4 weeks by default, or on a custom date', function () {
    $this->actingAs(staff('Manage:CalendarEntry'));
    $start = PortalTime::today();
    $base = ['type' => 'event', 'repeat' => true, 'date' => $start->format('Y-m-d'), 'freq' => 'weekly', 'interval' => 1, 'weekday' => 4];

    Livewire::test(CreateCalendarEntry::class)->fillForm($base + ['title' => 'Default'])->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateCalendarEntry::class)->fillForm($base + ['title' => 'Custom', 'repeat_for' => 'custom', 'until' => $start->addDays(50)->format('Y-m-d')])->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateCalendarEntry::class)->fillForm($base + ['title' => 'Missing', 'repeat_for' => 'custom'])->call('create')->assertHasFormErrors(['until' => 'required']);

    expect(CalendarSeries::firstWhere('title', 'Default')->until->format('Y-m-d'))->toBe($start->addDays(27)->format('Y-m-d'))
        ->and(CalendarSeries::firstWhere('title', 'Custom')->until->format('Y-m-d'))->toBe($start->addDays(50)->format('Y-m-d'))
        ->and(CalendarSeries::where('title', 'Missing')->exists())->toBeFalse();
});

it('shows the admin resource to super_admin', function () {
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $this->actingAs(User::factory()->create()->assignRole($role));

    $this->get(CalendarEntryResource::getUrl())->assertOk();
});

it('edit page warns about removed teams and removing one deletes its rota dates and notes', function () {
    $music = PortalSection::factory()->create();
    $media = PortalSection::factory()->create();
    $entry = CalendarEntry::factory()->create(['date' => now()->addDays(3)->format('Y-m-d')]);
    $entry->sections()->attach([$music->id, $media->id]);
    $rota = Rota::factory()->create(['portal_section_id' => $media->id]);
    RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $entry->id]);
    $this->actingAs(staff('Manage:CalendarEntry'));

    Livewire::test(EditCalendarEntry::class, ['record' => $entry->getRouteKey()])
        ->assertSee('Removing a team deletes its rota dates and notes on this entry.')
        ->fillForm(['section_ids' => [$music->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(RotaDate::count())->toBe(0);
});

function resourceSeries(): array
{
    $user = staff('Manage:CalendarEntry');
    test()->actingAs($user);
    $series = app(\App\Portal\Calendar\CalendarSeriesService::class)->create($user, [
        'title' => 'Prayer', 'starts_on' => PortalTime::today()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], null);

    return $series->entries()->orderBy('date')->get()->all();
}

it('deletes just one series entry from the admin list', function () {
    $entries = resourceSeries();
    $before = CalendarEntry::count();

    Livewire::test(ListCalendarEntries::class)
        ->callAction(\Filament\Actions\Testing\TestAction::make('delete')->table($entries[2]), ['scope' => 'this'])
        ->assertHasNoActionErrors();

    expect(CalendarEntry::count())->toBe($before - 1)
        ->and(CalendarEntry::find($entries[2]->id))->toBeNull()
        ->and(CalendarEntry::find($entries[3]->id))->not->toBeNull();
});

it('deletes this and following series entries from the admin list, keeping earlier ones', function () {
    $entries = resourceSeries();

    Livewire::test(ListCalendarEntries::class)
        ->callAction(\Filament\Actions\Testing\TestAction::make('delete')->table($entries[2]), ['scope' => 'following'])
        ->assertHasNoActionErrors();

    expect(CalendarEntry::pluck('id')->sort()->values()->all())->toBe(collect([$entries[0]->id, $entries[1]->id])->sort()->values()->all());
});

it('deletes a standalone entry from the admin list', function () {
    $this->actingAs(staff('Manage:CalendarEntry'));
    $entry = CalendarEntry::factory()->create();

    Livewire::test(ListCalendarEntries::class)
        ->callAction(\Filament\Actions\Testing\TestAction::make('delete')->table($entry));

    expect(CalendarEntry::find($entry->id))->toBeNull();
});

it('refuses to delete from the admin list without Manage:CalendarEntry', function () {
    $entry = CalendarEntry::factory()->create();
    $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => 'editor', 'guard_name' => 'web'])));

    $this->get(CalendarEntryResource::getUrl())->assertForbidden();
    expect(CalendarEntry::find($entry->id))->not->toBeNull();
});
