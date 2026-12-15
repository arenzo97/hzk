<?php

namespace Tests\Feature\Rota\RotaCalendarEntriesTest;

use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\Rotas\PublishedRotaTable;
use App\Portal\Rotas\RotaCalendar;
use App\Portal\Rotas\RotaPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
    Notification::fake();
});

afterEach(fn () => Carbon::setTestNow());

function entryFor(PortalSection $section, string $date, string $title = 'Sunday Service', ?string $startsAt = null): CalendarEntry
{
    $entry = CalendarEntry::factory()->create(['date' => $date, 'title' => $title, 'starts_at' => $startsAt]);
    $entry->sections()->attach($section->id);

    return $entry;
}

function rotaIn(PortalSection $section): Rota
{
    return Rota::factory()->for($section, 'section')->create();
}

function admin(PortalSection $section): User
{
    $user = User::factory()->create();
    Members::add($section, $user, PortalRole::Admin);

    return $user;
}

function holder(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));

    return $user;
}

/** A published rota with Ann on one entry. */
function publishedWithAnn(): array
{
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $entry = entryFor($section, '2026-02-15', 'Morning');
    $date = app(RotaCalendar::class)->toggleEntry($rota, $entry);
    $ann = User::factory()->create(['first_name' => 'Ann', 'last_name' => 'Test']);
    $person = Members::add($section, $ann);
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'person_id' => $person->id]);
    app(RotaPublisher::class)->publish($rota);

    return [$section, $rota, $entry, $date, $person];
}

it('toggling an entry adds and removes a rota date', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $entry = entryFor($section, '2026-02-15', 'Morning');
    $calendar = app(RotaCalendar::class);

    $date = $calendar->toggleEntry($rota, $entry);

    expect($date)->toBeInstanceOf(RotaDate::class)
        ->and($date->calendar_entry_id)->toBe($entry->id)
        ->and($date->date->format('Y-m-d'))->toBe('2026-02-15')
        ->and($date->label)->toBe('Morning');

    expect($calendar->toggleEntry($rota, $entry))->toBeNull()
        ->and($rota->dates()->count())->toBe(0);
});

it('cannot add an entry not linked to the section', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $elsewhere = entryFor(PortalSection::factory()->create(), '2026-02-15');

    expect(fn () => app(RotaCalendar::class)->toggleEntry($rota, $elsewhere))->toThrow(InvalidArgumentException::class);
    expect($rota->dates()->count())->toBe(0);
});

it('cannot add a past entry', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $past = entryFor($section, '2026-02-09');

    expect(fn () => app(RotaCalendar::class)->toggleEntry($rota, $past))->toThrow(InvalidArgumentException::class);
    expect($rota->dates()->count())->toBe(0);
});

it('a rota can cover two entries on the same day', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $evening = entryFor($section, '2026-02-15', 'Evening', '18:00');
    $morning = entryFor($section, '2026-02-15', 'Morning', '10:30');
    $calendar = app(RotaCalendar::class);

    $calendar->toggleEntry($rota, $evening);
    $calendar->toggleEntry($rota, $morning);

    expect($rota->dates()->get()->map->label->all())->toBe(['Morning', 'Evening']);

    $day = collect($calendar->month($rota, 2026, 2))->flatten(1)->first(fn ($d) => $d['date']->format('Y-m-d') === '2026-02-15');
    expect(collect($day['entries'])->map(fn ($e) => [$e['entry']->title, $e['rotaDate'] !== null])->all())
        ->toBe([['Morning', true], ['Evening', true]]);
});

it('addSeries adds the series\' future entries once', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $series = app(CalendarSeriesService::class)->create(holder(), [
        'title' => 'Sunday Service',
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7],
        'starts_on' => '2026-02-01',
        'until' => '2026-03-01',
        'section_ids' => [$section->id],
    ], null);
    $unlinked = $series->entries()->whereDate('date', '2026-02-22')->firstOrFail();
    $unlinked->sections()->detach();

    $calendar = app(RotaCalendar::class);

    expect($calendar->addSeries($rota, $series))->toBe(2)
        ->and($rota->dates()->get()->map(fn ($d) => $d->date->format('Y-m-d'))->all())->toBe(['2026-02-15', '2026-03-01'])
        ->and($calendar->addSeries($rota, $series))->toBe(0);
});

it('addSeries survives a double submit that adds the same entry first', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $series = app(CalendarSeriesService::class)->create(holder(), [
        'title' => 'Sunday Service',
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7],
        'starts_on' => '2026-02-15',
        'until' => '2026-03-01',
        'section_ids' => [$section->id],
    ], null);
    $first = $series->entries()->orderBy('date')->firstOrFail();
    $raced = false;
    // The other submit adds the first entry right after this one has read which entries are missing.
    DB::listen(function ($query) use (&$raced, $rota, $first) {
        if (! $raced && str_contains($query->sql, 'calendar_series_id')) {
            $raced = true;
            DB::table('rota_dates')->insert(['rota_id' => $rota->id, 'calendar_entry_id' => $first->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    expect(app(RotaCalendar::class)->addSeries($rota, $series))->toBe(2)
        ->and($rota->dates()->count())->toBe(3);
});

it('createTeamEntry creates an entry owned by and linked to the section', function () {
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);

    $date = app(RotaCalendar::class)->createTeamEntry($rota, admin($section), [
        'date' => '2026-02-20', 'starts_at' => '19:00', 'ends_at' => '21:00', 'title' => 'Rehearsal', 'venue' => 'Hall',
    ]);

    $entry = $date->entry;
    expect($entry->owner_section_id)->toBe($section->id)
        ->and($entry->sections->pluck('id')->all())->toBe([$section->id])
        ->and($date->rota_id)->toBe($rota->id)
        ->and($date->label)->toBe('Rehearsal');

    $added = app(RotaCalendar::class)->createTeamSeries($rota, admin($section), [
        'title' => 'Practice', 'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 4],
        'starts_on' => '2026-02-11', 'until' => '2026-02-26',
    ]);
    expect($added)->toBe(3)->and($rota->dates()->count())->toBe(4);
});

it('moving a published entry shows in pending changes for the people on it', function () {
    [$section, $rota, $entry, $date, $person] = publishedWithAnn();
    $publisher = app(RotaPublisher::class);
    expect($publisher->pendingChanges($rota->fresh())->isEmpty())->toBeTrue();

    $entry->update(['date' => '2026-02-16']);

    $changes = $publisher->pendingChanges($rota->fresh());
    expect(collect($changes->added)->map(fn ($c) => $c['person']->id.'@'.$c['date']->format('Y-m-d'))->all())->toBe([$person->id.'@2026-02-16'])
        ->and(collect($changes->removed)->map(fn ($c) => $c['person']->id.'@'.$c['date']->format('Y-m-d'))->all())->toBe([$person->id.'@2026-02-15']);
});

it('retitling a published entry shows in pending changes', function () {
    [$section, $rota, $entry, $date, $person] = publishedWithAnn();

    $entry->update(['title' => 'Evening']);

    $changes = app(RotaPublisher::class)->pendingChanges($rota->fresh());
    expect(collect($changes->added)->pluck('label')->all())->toBe(['Evening'])
        ->and(collect($changes->removed)->pluck('label')->all())->toBe(['Morning']);
});

it('deleting an entry removes its rota dates; the snapshot keeps the row until Publish changes, which reports it removed', function () {
    [$section, $rota, $entry, $date, $person] = publishedWithAnn();

    $entry->delete();

    expect(RotaDate::query()->whereKey($date->id)->exists())->toBeFalse();
    $row = RotaPublishedAssignment::query()->where('rota_id', $rota->id)->sole();
    expect($row->calendar_entry_id)->toBeNull()->and($row->label)->toBe('Morning');

    $changes = app(RotaPublisher::class)->publishChanges($rota->fresh());
    expect(collect($changes->removed)->map(fn ($c) => $c['person']->id.':'.$c['label'])->all())->toBe([$person->id.':Morning'])
        ->and(RotaPublishedAssignment::query()->where('rota_id', $rota->id)->count())->toBe(0);
});

it('unlinking the section from an entry removes the section\'s rota dates on it', function () {
    $owner = PortalSection::factory()->create();
    $section = PortalSection::factory()->create();
    $rota = rotaIn($section);
    $ownersRota = rotaIn($owner);
    $entry = CalendarEntry::factory()->create(['date' => '2026-02-15', 'owner_section_id' => $owner->id]);
    $entry->sections()->attach([$owner->id, $section->id]);
    app(RotaCalendar::class)->toggleEntry($rota, $entry);
    app(RotaCalendar::class)->toggleEntry($ownersRota, $entry);

    app(CalendarEntries::class)->unlinkSection(admin($owner), $entry, $section);

    expect($rota->dates()->count())->toBe(0)->and($ownersRota->dates()->count())->toBe(1);
});

it('the published table reads label from the entry title at publish time', function () {
    [$section, $rota, $entry] = publishedWithAnn();

    $row = RotaPublishedAssignment::query()->where('rota_id', $rota->id)->sole();
    expect($row->calendar_entry_id)->toBe($entry->id)
        ->and($row->date->format('Y-m-d'))->toBe('2026-02-15')
        ->and($row->label)->toBe('Morning');

    $entry->update(['title' => 'Renamed']);

    $table = PublishedRotaTable::for($rota->fresh());
    expect($table->rows->first()['label'])->toBe('Morning');
});
