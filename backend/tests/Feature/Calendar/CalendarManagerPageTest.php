<?php

namespace Tests\Feature\Calendar\CalendarManagerPageTest;

use App\Filament\Portal\Pages\CalendarManager;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\PortalTime;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

const URL = 'http://portal.hzk.test';

function holder(): User
{
    $role = Role::firstOrCreate(['name' => 'calendar-manager', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));

    return User::factory()->create()->assignRole($role);
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music']);
    $this->media = PortalSection::factory()->create(['name' => 'Media']);
});

it('shows the Calendar nav item and page only to Manage:CalendarEntry holders', function () {
    $member = User::factory()->create();
    Members::add($this->music, $member);

    $this->actingAs($member)->get(URL.'/')->assertOk()->assertDontSee('/calendar');
    $this->actingAs($member)->get(URL.'/calendar')->assertNotFound();

    $this->actingAs(holder())->get(URL.'/')->assertOk()->assertSee(URL.'/calendar');
    $this->actingAs(holder())->get(URL.'/calendar')->assertOk();
});

it('creates a central entry linked to two sections', function () {
    $this->actingAs(holder());
    $date = PortalTime::today()->addDays(3)->format('Y-m-d');

    Livewire::test(CalendarManager::class)
        ->callAction('newEntry', [
            'type' => 'event', 'repeat' => false, 'date' => $date, 'title' => 'Joint night',
            'starts_at' => '19:00', 'ends_at' => '21:00', 'venue' => 'Hall',
            'section_ids' => [$this->music->id, $this->media->id],
        ])
        ->assertHasNoActionErrors();

    $entry = CalendarEntry::firstWhere('title', 'Joint night');
    expect($entry->owner_section_id)->toBeNull()
        ->and($entry->sections->pluck('id')->sort()->values()->all())->toBe([$this->music->id, $this->media->id])
        ->and($entry->starts_at)->toStartWith('19:00');
});

it('creates a holiday with no sections', function () {
    $this->actingAs(holder());

    Livewire::test(CalendarManager::class)
        ->callAction('newEntry', [
            'type' => 'holiday', 'repeat' => false, 'date' => PortalTime::today()->addDays(5)->format('Y-m-d'),
            'title' => 'Bank holiday', 'section_ids' => [$this->music->id],
        ])
        ->assertHasNoActionErrors();

    $entry = CalendarEntry::firstWhere('title', 'Bank holiday');
    expect($entry->type->value)->toBe('holiday')->and($entry->sections)->toHaveCount(0);
});

it('creates a monthly-first-Sunday series', function () {
    $this->actingAs(holder());

    Livewire::test(CalendarManager::class)
        ->callAction('newEntry', [
            'type' => 'event', 'repeat' => true, 'date' => PortalTime::today()->format('Y-m-d'),
            'title' => 'Communion', 'repeat_for' => '1y', 'freq' => 'monthly', 'nth' => 1, 'weekday' => 7,
            'section_ids' => [$this->music->id],
        ])
        ->assertHasNoActionErrors();

    $series = CalendarSeries::firstWhere('title', 'Communion');
    expect($series->rule)->toBe(['freq' => 'monthly', 'nth' => 1, 'weekday' => 7])
        ->and($series->entries()->count())->toBeGreaterThanOrEqual(11)
        ->and($series->entries->every(fn ($e) => $e->date->dayOfWeekIso === 7 && $e->date->day <= 7))->toBeTrue();
});

it('repeats a new series for 4 weeks by default, or until a chosen date', function () {
    $this->actingAs(holder());
    $start = PortalTime::today();
    $base = ['type' => 'event', 'repeat' => true, 'date' => $start->format('Y-m-d'), 'freq' => 'weekly', 'interval' => 1, 'weekday' => 7, 'section_ids' => [$this->music->id]];

    Livewire::test(CalendarManager::class)->callAction('newEntry', $base + ['title' => 'Default'])->assertHasNoActionErrors();
    Livewire::test(CalendarManager::class)->callAction('newEntry', $base + ['title' => 'Custom', 'repeat_for' => 'custom', 'until' => $start->addDays(40)->format('Y-m-d')])->assertHasNoActionErrors();
    Livewire::test(CalendarManager::class)->callAction('newEntry', $base + ['title' => 'Year', 'repeat_for' => '1y'])->assertHasNoActionErrors();

    expect(CalendarSeries::firstWhere('title', 'Default')->until->format('Y-m-d'))->toBe($start->addDays(27)->format('Y-m-d'))
        ->and(CalendarSeries::firstWhere('title', 'Custom')->until->format('Y-m-d'))->toBe($start->addDays(40)->format('Y-m-d'))
        ->and(CalendarSeries::firstWhere('title', 'Year')->until->format('Y-m-d'))->toBe($start->addYearNoOverflow()->subDay()->format('Y-m-d'));
});

it('edits this one entry of a series and detaches it', function () {
    $user = holder();
    $this->actingAs($user);
    $series = app(CalendarSeriesService::class)->create($user, [
        'title' => 'Prayer', 'starts_on' => PortalTime::today()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], null);
    $second = $series->entries()->orderBy('date')->skip(1)->first();

    Livewire::test(CalendarManager::class)
        ->callAction(TestAction::make('edit')->table($second), [
            'scope' => 'this', 'title' => 'Prayer special', 'date' => $second->date->format('Y-m-d'),
            'type' => 'event', 'section_ids' => [],
        ])
        ->assertHasNoActionErrors();

    expect($second->refresh()->title)->toBe('Prayer special')->and($second->is_detached)->toBeTrue()
        ->and($series->entries()->where('title', 'Prayer')->count())->toBeGreaterThan(5);
});

it('edit this and following splits the series', function () {
    $user = holder();
    $this->actingAs($user);
    $series = app(CalendarSeriesService::class)->create($user, [
        'title' => 'Prayer', 'starts_on' => PortalTime::today()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], null);
    $entries = $series->entries()->orderBy('date')->get();
    $from = $entries[2];

    Livewire::test(CalendarManager::class)
        ->callAction(TestAction::make('edit')->table($from), [
            'scope' => 'following', 'title' => 'Evening prayer', 'date' => $from->date->format('Y-m-d'),
            'type' => 'event', 'section_ids' => [],
        ])
        ->assertHasNoActionErrors();

    expect(CalendarSeries::count())->toBe(2)
        ->and($entries[1]->refresh()->title)->toBe('Prayer')
        ->and($from->refresh()->title)->toBe('Evening prayer')
        ->and($from->series->id)->not->toBe($series->id);
});

it('groups the row actions in one menu', function () {
    $this->actingAs(holder());
    $entry = CalendarEntry::factory()->create();

    Livewire::test(CalendarManager::class)
        ->assertActionExists(TestAction::make('edit')->table($entry))
        ->assertActionExists(TestAction::make('delete')->table($entry))
        ->assertActionDoesNotExist(TestAction::make('deleteFuture')->table($entry));
});

it('deletes a standalone entry', function () {
    $this->actingAs(holder());
    $other = CalendarEntry::factory()->create();

    Livewire::test(CalendarManager::class)->callAction(TestAction::make('delete')->table($other));

    expect(CalendarEntry::count())->toBe(0);
});

function deleteSeries(): array
{
    $user = holder();
    test()->actingAs($user);
    $series = app(CalendarSeriesService::class)->create($user, [
        'title' => 'Prayer', 'starts_on' => PortalTime::today()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], null);

    return $series->entries()->orderBy('date')->get()->all();
}

it('deletes just one series entry', function () {
    $entries = deleteSeries();
    $before = CalendarEntry::count();

    Livewire::test(CalendarManager::class)
        ->callAction(TestAction::make('delete')->table($entries[2]), ['scope' => 'this'])
        ->assertHasNoActionErrors();

    expect(CalendarEntry::count())->toBe($before - 1)
        ->and(CalendarEntry::find($entries[2]->id))->toBeNull()
        ->and(CalendarEntry::find($entries[3]->id))->not->toBeNull();
});

it('deletes a series entry and all following, keeping earlier ones', function () {
    $entries = deleteSeries();

    Livewire::test(CalendarManager::class)
        ->callAction(TestAction::make('delete')->table($entries[2]), ['scope' => 'following'])
        ->assertHasNoActionErrors();

    expect(CalendarEntry::pluck('id')->sort()->values()->all())->toBe(collect([$entries[0]->id, $entries[1]->id])->sort()->values()->all());
});

it('refuses to delete for a user without the permission', function () {
    $entry = CalendarEntry::factory()->create();
    $this->actingAs(User::factory()->create());

    Livewire::test(CalendarManager::class)->assertStatus(404);

    expect(CalendarEntry::find($entry->id))->not->toBeNull();
});

it('filters by team, type and from date', function () {
    $this->actingAs(holder());
    $a = CalendarEntry::factory()->create(['date' => PortalTime::today()->addDays(2)->format('Y-m-d')]);
    $a->sections()->attach($this->music->id);
    $b = CalendarEntry::factory()->create(['date' => PortalTime::today()->addDays(40)->format('Y-m-d')]);
    $b->sections()->attach($this->media->id);
    $h = CalendarEntry::factory()->holiday()->create(['date' => PortalTime::today()->addDays(3)->format('Y-m-d')]);

    Livewire::test(CalendarManager::class)
        ->filterTable('section', $this->music->id)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $h])
        ->removeTableFilter('section')
        ->filterTable('type', 'holiday')->assertCanSeeTableRecords([$h])->assertCanNotSeeTableRecords([$a, $b]);
});

it('hides date and type for this and following, and keeps them for this one', function () {
    $user = holder();
    $this->actingAs($user);
    $series = app(CalendarSeriesService::class)->create($user, [
        'title' => 'Prayer', 'starts_on' => PortalTime::today()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], null);
    $from = $series->entries()->orderBy('date')->skip(1)->first();

    Livewire::test(CalendarManager::class)
        ->mountAction(TestAction::make('edit')->table($from))
        ->assertFormFieldVisible('date')
        ->assertFormFieldVisible('type')
        ->fillForm(['scope' => 'following'])
        ->assertFormFieldHidden('date')
        ->assertFormFieldHidden('type')
        ->assertFormFieldVisible('title');
});

it('warns in the edit form that removed teams lose their rota dates and notes', function () {
    $this->actingAs(holder());
    $entry = CalendarEntry::factory()->create(['date' => PortalTime::today()->addDays(3)->format('Y-m-d')]);
    $entry->sections()->attach($this->music->id);

    $page = Livewire::test(CalendarManager::class)->mountAction(TestAction::make('edit')->table($entry));
    $help = function (string $name) use ($page): string {
        $field = $page->instance()->{$page->instance()->getMountedActionSchemaName()}->getFlatFields()[$name];

        return collect($field->getChildSchema($field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [])
            ->map(fn ($text) => (string) $text->getContent())->implode(' ');
    };

    expect($help('section_ids'))->toBe('Removing a team deletes its rota dates and notes on this entry.');

    $page->fillForm(['type' => 'holiday']);

    expect($help('type'))->toContain("every team's rota dates and notes on this entry will be deleted");
});
