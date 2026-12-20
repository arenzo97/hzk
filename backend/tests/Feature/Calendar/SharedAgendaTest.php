<?php

namespace Tests\Feature\Calendar\SharedAgendaTest;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\RotaRole;
use App\Portal\Calendar\SharedAgenda;
use App\Portal\PortalTime;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->today = PortalTime::today();
});

function sEntry(array $sections, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create($extra);
    $entry->sections()->attach(array_map(fn ($s) => $s->id, $sections));

    return $entry;
}

function sText(PortalSection $section, string $name, array $sharedWith = [], int $sort = 5): CalendarModule
{
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => $sort]);
    $module->sharedWith()->attach(array_map(fn ($s) => $s->id, $sharedWith));

    return $module;
}

function sWrite(CalendarModule $module, CalendarEntry $entry, string $body): void
{
    CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => $body]);
}

function sAssign(Rota $rota, CalendarEntry $entry, string $role, string $name): void
{
    RotaPublishedAssignment::create([
        'rota_id' => $rota->id, 'calendar_entry_id' => $entry->id, 'date' => $entry->date->format('Y-m-d'), 'label' => 'x',
        'role_name' => $role, 'role_sort' => 1, 'person_name' => $name, 'person_id' => null, 'note' => null,
    ]);
}

function sNames(array $blocks): array
{
    return collect($blocks)->map(fn (array $b) => $b['module']->name)->all();
}

it('returns the team\'s entries, holidays and visible modules for the dates', function () {
    $from = $this->today->addDay();
    $to = $this->today->addDays(10);
    $day = fn (int $n) => $this->today->addDays($n)->format('Y-m-d');

    $inside = sEntry([$this->music, $this->media], ['date' => $day(3), 'title' => 'Sunday Service']);
    $holiday = CalendarEntry::factory()->holiday()->create(['date' => $day(5), 'title' => 'Bank holiday']);
    $outside = sEntry([$this->music], ['date' => $day(30), 'title' => 'Too late']);
    $mediaOnly = sEntry([$this->media], ['date' => $day(4), 'title' => 'Media only']);

    sWrite(sText($this->music, 'Notes'), $inside, '<p>Own text</p>');
    sWrite(sText($this->media, 'Setup', [$this->music]), $inside, '<p>Shared setup</p>');
    sWrite(sText($this->media, 'Private', [], 6), $inside, '<p>Unshared</p>');

    $agenda = SharedAgenda::for($this->music, $from, $to);
    $ids = $agenda['months']->flatten()->map->getKey()->all();

    expect($agenda['section']->is($this->music))->toBeTrue()
        ->and($agenda['from']->equalTo($from))->toBeTrue()
        ->and($agenda['to']->equalTo($to))->toBeTrue()
        ->and($ids)->toContain($inside->id, $holiday->id)
        ->and($ids)->not->toContain($outside->id, $mediaOnly->id)
        ->and($agenda['months']->keys()->all())->toBe(collect([$day(3), $day(5)])->map(fn ($d) => substr($d, 0, 7))->unique()->values()->all())
        ->and(sNames($agenda['blocks'][$inside->id]))->toBe(['Notes', 'Setup'])
        ->and(array_key_exists($holiday->id, $agenda['blocks']))->toBeFalse();
});

it('shows published rota data only', function () {
    $entry = sEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    $draft = Rota::factory()->create(['portal_section_id' => $this->music->id]);
    sAssign($rota, $entry, 'Bass', 'Published Pat');
    sAssign($draft, $entry, 'Drums', 'Draft Dan');
    $date = RotaDate::factory()->create(['rota_id' => $rota->id, 'calendar_entry_id' => $entry->id]);
    $role = RotaRole::factory()->create(['rota_id' => $rota->id, 'name' => 'Keys']);
    $dan = Person::factory()->create(['first_name' => 'Draft', 'last_name' => 'Dan']);
    RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $dan->id, 'rota_role_id' => $role->id]);

    $agenda = SharedAgenda::for($this->music, $this->today, $this->today->addDays(10));
    $json = json_encode($agenda['blocks'][$entry->id]);

    expect($json)->toContain('Published Pat')->not->toContain('Draft Dan');
});

it('resolves visibility at view time', function () {
    $entry = sEntry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $setup = sText($this->media, 'Setup', [$this->music]);
    sWrite($setup, $entry, '<p>Shared setup</p>');
    $range = [$this->today, $this->today->addDays(10)];

    expect(sNames(SharedAgenda::for($this->music, ...$range)['blocks'][$entry->id]))->toBe(['Setup']);

    $setup->sharedWith()->detach($this->music->id);

    expect(SharedAgenda::for($this->music, ...$range)['blocks'])->toBe([]);
});
