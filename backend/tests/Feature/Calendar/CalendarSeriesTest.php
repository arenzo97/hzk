<?php

namespace Tests\Feature\Calendar\CalendarSeriesTest;

use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Calendar\CalendarSeriesService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function manager(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));

    return $user;
}

function weeklySundays(array $extra = []): array
{
    return array_merge([
        'title' => 'Sunday Service',
        'venue' => 'Main hall',
        'starts_at' => '10:30',
        'ends_at' => '12:30',
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7],
        'starts_on' => '2026-02-15',
        'section_ids' => [],
    ], $extra);
}

function dates(CalendarSeries $series): array
{
    return $series->entries()->orderBy('date')->get()->map(fn ($e) => $e->date->format('Y-m-d'))->all();
}

it('lists every Sunday of a month', function () {
    $service = app(CalendarSeriesService::class);
    $rule = ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7];

    expect($service->occurrences($rule, CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-02-28')))
        ->toBe(['2026-02-01', '2026-02-08', '2026-02-15', '2026-02-22']);
    expect($service->occurrences($rule, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31')))
        ->toHaveCount(5);
});

it('steps every 2 weeks', function () {
    $rule = ['freq' => 'weekly', 'interval' => 2, 'weekday' => 7];

    expect(app(CalendarSeriesService::class)->occurrences($rule, CarbonImmutable::parse('2026-02-15'), CarbonImmutable::parse('2026-03-31')))
        ->toBe(['2026-02-15', '2026-03-01', '2026-03-15', '2026-03-29']);
});

it('finds the first Sunday and the last Friday of each month', function () {
    $service = app(CalendarSeriesService::class);
    $from = CarbonImmutable::parse('2026-03-01');
    $to = CarbonImmutable::parse('2026-05-31');

    expect($service->occurrences(['freq' => 'monthly', 'nth' => 1, 'weekday' => 7], $from, $to))
        ->toBe(['2026-03-01', '2026-04-05', '2026-05-03']);
    expect($service->occurrences(['freq' => 'monthly', 'nth' => -1, 'weekday' => 5], $from, $to))
        ->toBe(['2026-03-27', '2026-04-24', '2026-05-29']);
});

it('creates entries up to 12 months ahead', function () {
    $series = app(CalendarSeriesService::class)->create(manager(), weeklySundays(), null);

    $dates = dates($series);
    expect($dates)->toHaveCount(52)
        ->and($dates[0])->toBe('2026-02-15')
        ->and(end($dates))->toBe('2027-02-07');
    expect($series->entries()->first())
        ->title->toBe('Sunday Service')
        ->starts_at->toStartWith('10:30')
        ->is_detached->toBeFalse();
});

it('stops at until', function () {
    $series = app(CalendarSeriesService::class)->create(manager(), weeklySundays(['until' => '2026-03-01']), null);

    expect(dates($series))->toBe(['2026-02-15', '2026-02-22', '2026-03-01']);
});

it('adds the next month after time passes, and only once', function () {
    $service = app(CalendarSeriesService::class);
    $series = $service->create(manager(), weeklySundays(), null);

    expect($service->extend($series))->toBe(0);

    Carbon::setTestNow(CarbonImmutable::parse('2026-03-10 12:00', 'Europe/London'));

    expect($service->extend($series))->toBe(4);
    expect($service->extend($series))->toBe(0);
    expect(array_slice(dates($series->fresh()), -1))->toBe(['2027-03-07']);
});

it('copies the series sections onto its entries', function () {
    $music = PortalSection::factory()->create();
    $media = PortalSection::factory()->create();

    $series = app(CalendarSeriesService::class)->create(manager(), weeklySundays(['until' => '2026-03-01', 'section_ids' => [$music->id, $media->id]]), null);

    expect($series->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$music->id, $media->id]);
    foreach ($series->entries as $entry) {
        expect($entry->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$music->id, $media->id]);
    }
});

it('lets a Portal Admin make a team series linked to their section', function () {
    $section = PortalSection::factory()->create();
    $admin = User::factory()->create();
    Members::add($section, $admin, PortalRole::Admin);

    $series = app(CalendarSeriesService::class)->create($admin, weeklySundays(['until' => '2026-02-22']), $section);

    expect($series->owner_section_id)->toBe($section->id);
    expect($series->entries->every(fn ($e) => $e->owner_section_id === $section->id && $e->sections->pluck('id')->all() === [$section->id]))->toBeTrue();
});

it('splits a series for this and following, skipping detached entries', function () {
    $service = app(CalendarSeriesService::class);
    $user = manager();
    $series = $service->create($user, weeklySundays(['until' => '2026-03-15']), null);
    $entries = $series->entries()->orderBy('date')->get();
    $detached = $entries[2];
    $detached->update(['title' => 'Special', 'is_detached' => true]);

    $new = $service->updateFollowing($user, $entries[1], ['title' => 'Family Service', 'starts_at' => '11:00']);

    expect($new->id)->not->toBe($series->id)
        ->and($new->title)->toBe('Family Service')
        ->and($new->starts_on->format('Y-m-d'))->toBe('2026-02-22');
    expect($series->fresh()->until->format('Y-m-d'))->toBe('2026-02-21');
    expect(dates($series->fresh()))->toBe(['2026-02-15', '2026-03-01']);
    expect(dates($new))->toBe(['2026-02-22', '2026-03-08', '2026-03-15']);
    expect($new->entries()->orderBy('date')->get()->pluck('title')->unique()->all())->toBe(['Family Service']);
    expect($detached->fresh())->title->toBe('Special')->calendar_series_id->toBe($series->id);
    expect($entries[0]->fresh()->title)->toBe('Sunday Service');
});

it('deletes only today and future entries of a series', function () {
    $service = app(CalendarSeriesService::class);
    $user = manager();
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-02 12:00', 'Europe/London'));
    $series = CalendarSeries::factory()->create(['rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7], 'starts_on' => '2026-02-15']);
    foreach (['2026-02-15', '2026-02-22', '2026-03-02', '2026-03-08'] as $d) {
        CalendarEntry::factory()->create(['calendar_series_id' => $series->id, 'date' => $d]);
    }

    $service->deleteFuture($user, $series);

    expect(dates($series))->toBe(['2026-02-15', '2026-02-22']);
    expect($series->fresh()->until->format('Y-m-d'))->toBe('2026-03-01');
});

it('extends every series through the command', function () {
    $service = app(CalendarSeriesService::class);
    $series = $service->create(manager(), weeklySundays(), null);
    $ended = $service->create(manager(), weeklySundays(['until' => '2026-02-22']), null);
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-10 12:00', 'Europe/London'));

    $this->artisan('calendar:extend-series')->assertSuccessful();

    expect($series->entries()->count())->toBe(56);
    expect($ended->entries()->count())->toBe(2);
});

it('this and following removing a team deletes its rota dates and notes on the moved entries', function () {
    $music = PortalSection::factory()->create();
    $media = PortalSection::factory()->create();
    $service = app(CalendarSeriesService::class);
    $user = manager();
    $series = $service->create($user, weeklySundays(['until' => '2026-03-01', 'section_ids' => [$music->id, $media->id]]), null);
    $entries = $series->entries()->orderBy('date')->get();
    $rota = Rota::factory()->create(['portal_section_id' => $media->id]);
    $module = CalendarModule::create(['portal_section_id' => $media->id, 'kind' => 'text', 'name' => 'Notes', 'sort' => 5]);
    foreach ($entries as $entry) {
        RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $entry->id]);
        CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>x</p>']);
    }

    $service->updateFollowing($user, $entries[1], ['section_ids' => [$music->id]]);

    expect(RotaDate::query()->pluck('calendar_entry_id')->all())->toBe([$entries[0]->id]);
    expect(CalendarText::query()->pluck('calendar_entry_id')->all())->toBe([$entries[0]->id]);
});

it('links a Portal Admin\'s series to their own section only', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $admin = User::factory()->create();
    Members::add($section, $admin, PortalRole::Admin);
    $service = app(CalendarSeriesService::class);

    $series = $service->create($admin, weeklySundays(['until' => '2026-02-22', 'section_ids' => [$other->id]]), $section);

    expect($series->sections->pluck('id')->all())->toBe([$section->id]);

    $new = $service->updateFollowing($admin, $series->entries()->orderBy('date')->first(), ['title' => 'New', 'section_ids' => [$other->id]]);

    expect($new->sections->pluck('id')->all())->toBe([$section->id]);
    expect($new->entries->every(fn ($e) => $e->sections->pluck('id')->all() === [$section->id]))->toBeTrue();
});

it('does not recreate a deleted last entry when topping up', function () {
    $service = app(CalendarSeriesService::class);
    $series = $service->create(manager(), weeklySundays(), null);
    $series->entries()->whereDate('date', '2027-02-07')->delete();

    expect($service->extend($series->fresh()))->toBe(0);
    expect(array_slice(dates($series), -1))->toBe(['2027-01-31']);

    Carbon::setTestNow(CarbonImmutable::parse('2026-02-17 12:00', 'Europe/London'));

    expect($service->extend($series->fresh()))->toBe(1);
    expect(array_slice(dates($series), -2))->toBe(['2027-01-31', '2027-02-14']);
});

it('keeps the top-up cursor when splitting a series', function () {
    $service = app(CalendarSeriesService::class);
    $user = manager();
    $series = $service->create($user, weeklySundays(), null);
    $entries = $series->entries()->orderBy('date')->get();
    $entries->last()->delete();

    $new = $service->updateFollowing($user, $entries[1], ['title' => 'Renamed']);

    expect($service->extend($new->fresh()))->toBe(0);
    expect($service->extend($series->fresh()))->toBe(0);
});

it('a Portal Admin\'s this and following keeps teams a calendar manager linked to a moved entry', function () {
    $section = PortalSection::factory()->create();
    $guest = PortalSection::factory()->create();
    $admin = User::factory()->create();
    Members::add($section, $admin, PortalRole::Admin);
    $service = app(CalendarSeriesService::class);
    $series = $service->create($admin, weeklySundays(['until' => '2026-03-08']), $section);
    $entries = $series->entries()->orderBy('date')->get();
    $linked = $entries[2];
    $linked->sections()->attach($guest->id);
    $rota = Rota::factory()->create(['portal_section_id' => $guest->id]);
    $date = RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $linked->id]);
    $module = CalendarModule::create(['portal_section_id' => $guest->id, 'kind' => 'text', 'name' => 'Notes', 'sort' => 5]);
    $text = CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $linked->id, 'body' => '<p>x</p>']);

    $service->updateFollowing($admin, $entries[1], ['title' => 'Renamed']);

    expect($linked->fresh()->title)->toBe('Renamed')
        ->and($linked->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$section->id, $guest->id])
        ->and(RotaDate::query()->whereKey($date->id)->exists())->toBeTrue()
        ->and(CalendarText::query()->whereKey($text->id)->exists())->toBeTrue();

    $service->updateFollowing($admin, $linked->fresh(), ['title' => 'Again', 'section_ids' => []]);

    expect($linked->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$section->id, $guest->id])
        ->and(RotaDate::query()->whereKey($date->id)->exists())->toBeTrue();
});
