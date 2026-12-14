<?php

namespace Tests\Feature\Portal\Admin\CalendarEntryResourceTest;

use App\Filament\Resources\CalendarEntries\CalendarEntryResource;
use App\Filament\Resources\CalendarEntries\Pages\CreateCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\EditCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\ListCalendarEntries;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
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
        ->fillForm(['type' => 'event', 'repeat' => true, 'date' => $today, 'title' => 'Weekly', 'freq' => 'weekly', 'interval' => 2, 'weekday' => 4])
        ->call('create')->assertHasNoFormErrors();

    expect(CalendarEntry::where('title', 'One off')->exists())->toBeTrue()
        ->and(CalendarSeries::firstWhere('title', 'Weekly')->entries()->count())->toBeGreaterThan(10);
});

it('shows the admin resource to super_admin', function () {
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $this->actingAs(User::factory()->create()->assignRole($role));

    $this->get(CalendarEntryResource::getUrl())->assertOk();
});
