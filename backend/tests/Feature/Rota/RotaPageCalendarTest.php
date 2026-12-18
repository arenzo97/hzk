<?php

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaAvailabilityTable;
use App\Livewire\Portal\RotaMonthGrid;
use App\Mail\RotaMailLines;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\User;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

function pageMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function pageEntry(PortalSection $section, string $date, string $title = 'Service', ?string $startsAt = null): CalendarEntry
{
    $entry = CalendarEntry::factory()->create(['date' => $date, 'title' => $title, 'starts_at' => $startsAt]);
    $entry->sections()->attach($section->id);

    return $entry;
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->future = PortalTime::today()->addDays(10)->format('Y-m-d');
});

it('lets a manager add and remove an entry by clicking', function () {
    $entry = pageEntry($this->section, $this->future);
    $grid = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']);

    $grid->call('toggleEntry', $entry->id);
    expect($this->rota->dates()->count())->toBe(1);

    $grid->call('toggleEntry', $entry->id);
    expect($this->rota->dates()->count())->toBe(0);
});

it('ignores an entry that is not on the section calendar', function () {
    $foreign = CalendarEntry::factory()->create(['date' => $this->future]);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('toggleEntry', $foreign->id)->assertOk();

    expect($this->rota->dates()->count())->toBe(0);
});

it('refuses a member clicking in dates mode', function () {
    $this->rota->update(['availability_open' => true]);
    $entry = pageEntry($this->section, $this->future);
    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('toggleEntry', $entry->id)
        ->assertForbidden();

    expect($this->rota->dates()->count())->toBe(0);
});

it('lets a member cycle availability', function () {
    $this->rota->update(['availability_open' => true]);
    $date = RotaDate::factory()->for($this->rota)->on($this->future)->create();
    $member = pageMember($this->section);

    $grid = Livewire::actingAs($member)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability']);

    $grid->call('answer', $date->id);
    expect(Answer::where('person_id', $member->person_id)->first()->status)->toBe(AvailabilityStatus::Available);

    $grid->call('answer', $date->id);
    expect(Answer::where('person_id', $member->person_id)->first()->status)->toBe(AvailabilityStatus::Unavailable);

    $grid->call('answer', $date->id);
    expect(Answer::count())->toBe(0);
});

it('answers a past entry with a friendly notification', function () {
    $past = pageEntry($this->section, PortalTime::today()->subDays(2)->format('Y-m-d'));

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('toggleEntry', $past->id)
        ->assertOk()
        ->assertNotified();

    expect($this->rota->dates()->count())->toBe(0);
});

it('navigates between months', function () {
    $today = PortalTime::today();

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->assertSet('month', $today->month)
        ->call('nextMonth')
        ->assertSet('month', $today->addMonthNoOverflow()->month)
        ->call('previousMonth')->call('previousMonth')
        ->assertSet('month', $today->subMonthNoOverflow()->month);
});

it('creates a team entry through the New entry modal and adds it', function () {
    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('newEntry', ['date' => $this->future, 'title' => 'Rehearsal', 'starts_at' => '19:00', 'ends_at' => '21:00', 'venue' => 'Hall'])
        ->assertNotified();

    $date = $this->rota->dates()->sole();
    expect($date->label)->toBe('Rehearsal')
        ->and($date->entry->owner_section_id)->toBe($this->section->id)
        ->and(substr((string) $date->entry->starts_at, 0, 5))->toBe('19:00');
});

it('adds the upcoming entries of a series on the section calendar', function () {
    $series = CalendarSeries::factory()->create(['title' => 'Sunday Service']);
    $mine = collect([1, 8, 15])->map(fn ($n) => tap(pageEntry($this->section, PortalTime::today()->addDays($n)->format('Y-m-d'), 'Sunday Service'))->update(['calendar_series_id' => $series->id]));
    $other = CalendarSeries::factory()->create(['title' => 'Elsewhere']);
    CalendarEntry::factory()->create(['date' => $this->future, 'calendar_series_id' => $other->id]);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('addSeries', [])
        ->assertNotNotified('0 dates added');

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('addSeries', ['series' => $other->id]);
    expect($this->rota->dates()->count())->toBe(0);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('addSeries', ['series' => $series->id])
        ->assertNotified('3 dates added');

    expect($this->rota->dates()->pluck('calendar_entry_id')->sort()->values()->all())->toBe($mine->pluck('id')->sort()->values()->all());
});

it('creates a repeating team entry and adds its entries', function () {
    $start = PortalTime::today();

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('newSeries', [
            'title' => 'Practice', 'freq' => 'weekly', 'weekday' => 7, 'interval' => 1,
            'starts_on' => $start->format('Y-m-d'), 'repeat_for' => 'custom', 'until' => $start->addDays(27)->format('Y-m-d'),
        ])
        ->assertNotified('4 dates added');

    expect($this->rota->dates()->count())->toBe(4)
        ->and($this->rota->dates->every(fn ($d) => $d->date->dayOfWeekIso === 7 && $d->label === 'Practice'))->toBeTrue();
});

it('repeats a new team entry for 4 weeks when nothing is picked', function () {
    $start = PortalTime::today();

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('newSeries', ['title' => 'Practice', 'freq' => 'weekly', 'weekday' => 7, 'interval' => 1, 'starts_on' => $start->format('Y-m-d')])
        ->assertNotified();

    expect(CalendarSeries::firstWhere('title', 'Practice')->until->format('Y-m-d'))->toBe($start->addDays(27)->format('Y-m-d'));
});

it('repeats a new team entry for the chosen period, and needs a date for custom', function () {
    $start = PortalTime::today();
    $admin = pageMember($this->section, PortalRole::Admin);
    $grid = fn () => Livewire::actingAs($admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']);
    $data = ['title' => 'Practice', 'freq' => 'weekly', 'weekday' => 7, 'interval' => 1, 'starts_on' => $start->format('Y-m-d')];

    $grid()->callAction('newSeries', $data + ['repeat_for' => 'custom']);
    expect(CalendarSeries::where('title', 'Practice')->exists())->toBeFalse();
    $grid()->callAction('newSeries', $data + ['repeat_for' => '6m'])->assertNotified();

    expect(CalendarSeries::firstWhere('title', 'Practice')->until->format('Y-m-d'))->toBe($start->addMonthsNoOverflow(6)->subDay()->format('Y-m-d'));
});

it('shows the section entries as chips with their time, and no date editing', function () {
    pageEntry($this->section, $this->future, 'Morning <b>', '10:30');
    CalendarEntry::factory()->create(['date' => $this->future, 'title' => 'Not ours']);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->assertSee('Morning <b>')->assertSee('10:30')->assertDontSee('Not ours')
        ->assertDontSeeHtml('editDate')->assertDontSee('Repeat…');
});

it('sends the availability request email once when toggling', function () {
    Notification::fake();
    pageMember($this->section);

    $grid = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']);

    $grid->call('toggleCollecting');
    expect($this->rota->fresh()->availability_open)->toBeTrue();
    Notification::assertSentTimes(RotaAvailabilityRequestNotification::class, 2);

    $grid->call('toggleCollecting');
    expect($this->rota->fresh()->availability_open)->toBeFalse();

    $grid->call('toggleCollecting');
    expect($this->rota->fresh()->availability_open)->toBeTrue();
    Notification::assertSentTimes(RotaAvailabilityRequestNotification::class, 2);
});

it('refuses a member toggling collection', function () {
    $this->rota->update(['availability_open' => true]);
    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('toggleCollecting')
        ->assertForbidden();

    expect($this->rota->fresh()->availability_open)->toBeTrue();
});

it('shows the answers table to a manager and refuses it to a member', function () {
    $this->rota->update(['availability_open' => true]);
    $date = RotaDate::factory()->for($this->rota)->on($this->future)->create();
    $member = pageMember($this->section);
    $member->person->update(['first_name' => 'Zed', 'last_name' => 'Member']);
    Answer::create(['rota_date_id' => $date->id, 'person_id' => $member->person_id, 'status' => AvailabilityStatus::Unavailable]);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])
        ->call('setView', 'person')
        ->assertSee('Zed Member')
        ->assertSeeHtml('class="is-no"')
        ->assertSeeHtml('wire:poll.5s.visible');

    Livewire::actingAs($member)->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])->assertForbidden();
});

it('refuses tampering with the locked rota id', function () {
    $other = Rota::factory()->create();

    expect(fn () => Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->set('rotaId', $other->id))->toThrow(Exception::class, 'Cannot update locked property');
});

it('404s a rota from another section and a hidden draft for members', function () {
    $other = Rota::factory()->create();
    $admin = pageMember($this->section, PortalRole::Admin);
    $base = 'http://portal.hzk.test/sections/'.$this->section->slug.'/rotas/';

    $this->actingAs($admin)->get($base.$other->id)->assertNotFound();
    $this->actingAs(pageMember($this->section))->get($base.$this->rota->id)->assertNotFound();
});

it('renders tabs per role', function () {
    $url = RotaPage::urlFor($this->section, $this->rota);

    $this->actingAs(pageMember($this->section, PortalRole::Admin))->get($url)
        ->assertOk()->assertSee('Dates')->assertSee('Availability')->assertSee('portal-steps', false);

    $this->rota->update(['availability_open' => true]);
    $this->actingAs(pageMember($this->section))->get($url)
        ->assertOk()->assertDontSee('Calendar')->assertSee('Give your availability');
});

it('builds the mail rota url as the absolute form of the page url', function () {
    $path = parse_url(RotaPage::urlFor($this->section, $this->rota), PHP_URL_PATH);

    expect(RotaMailLines::rotaUrl($this->rota))->toBe('http://portal.hzk.test'.$path);
});

it('hides the availability prompt and grid from a ViewAll non-member', function () {
    $this->rota->update(['status' => 'published', 'availability_open' => true]);
    Permission::findOrCreate('ViewAll:PortalSection', 'web');
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('ViewAll:PortalSection');
    $url = RotaPage::urlFor($this->section, $this->rota);

    $this->actingAs($viewer)->get($url)->assertOk()
        ->assertDontSee('Give your availability')->assertDontSee('portal-month');

    $this->actingAs(pageMember($this->section))->get($url)->assertOk()
        ->assertSee('Give your availability')->assertSee('portal-month');
});

it('refuses availability on a past rota date with a notification', function () {
    $this->rota->update(['availability_open' => true]);
    $this->rota->update(['status' => 'published']);
    $past = PortalTime::today()->subDays(3)->format('Y-m-d');
    $date = RotaDate::factory()->for($this->rota)->on($past)->create();

    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('answer', $date->id)->assertOk()->assertNotified();

    expect(Answer::count())->toBe(0);
});

it('refuses availability while collection is closed with a notification', function () {
    $this->rota->update(['status' => 'published']);
    $date = RotaDate::factory()->for($this->rota)->on($this->future)->create();

    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('answer', $date->id)->assertOk()->assertNotified();

    expect(Answer::count())->toBe(0);
});

it('clamps tampered year and month', function () {
    $today = PortalTime::today();

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->set('month', 99)->assertOk()->assertSet('month', $today->month)
        ->set('month', 0)->assertOk()->assertSet('month', $today->month)
        ->set('year', -5)->assertOk()->assertSet('year', $today->year);
});

it('rolls December over to January', function () {
    Carbon\Carbon::setTestNow('2026-12-15 10:00:00');

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->assertSet('year', 2026)->assertSet('month', 12)
        ->call('nextMonth')->assertSet('year', 2027)->assertSet('month', 1)
        ->call('previousMonth')->assertSet('year', 2026)->assertSet('month', 12);
});

function wireClicks(string $html, string $method = 'answer'): int
{
    return substr_count($html, 'wire:click="'.$method.'(');
}

function availabilityHtml($test, User $viewer): string
{
    return Livewire::actingAs($viewer)
        ->test(RotaMonthGrid::class, ['rotaId' => $test->rota->id, 'mode' => 'availability'])
        ->html();
}

it('renders clickable buttons only on answerable rota dates in availability mode', function () {
    $this->rota->update(['availability_open' => true]);
    $today = PortalTime::today();
    $upcoming = $today->addDays(1)->month === $today->month ? [$today->addDays(1), $today->addDays(2)] : [$today, $today];
    $upcoming = array_values(array_unique(array_map(fn ($d) => $d->format('Y-m-d'), $upcoming)));
    $ids = [];
    foreach ($upcoming as $d) {
        $ids[] = RotaDate::factory()->for($this->rota)->on($d)->create()->id;
    }
    $past = $today->subDays(1);
    if ($past->month === $today->month) {
        RotaDate::factory()->for($this->rota)->on($past->format('Y-m-d'))->create();
    }
    pageEntry($this->section, $upcoming[0], 'Not on this rota');

    $html = availabilityHtml($this, pageMember($this->section));

    expect(wireClicks($html))->toBe(count($upcoming))->and($html)->not->toContain('Not on this rota');
    foreach ($ids as $id) {
        expect($html)->toContain("answer({$id})");
    }
    expect($html)->toContain('Tap a highlighted entry to set your availability');
});

it('locks past rota dates and shows their answer without a button', function () {
    $this->rota->update(['availability_open' => true]);
    $member = pageMember($this->section);
    $past = PortalTime::today()->subDays(2);
    $date = RotaDate::factory()->for($this->rota)->on($past->format('Y-m-d'))->create();
    Answer::create(['rota_date_id' => $date->id, 'person_id' => $member->person_id, 'status' => AvailabilityStatus::Available]);

    $html = availabilityHtml($this, $member);

    expect(wireClicks($html))->toBe(0)
        ->and($html)->toContain('Past date')->toContain('Available')->toContain('is-locked');
});

it('makes every rota date non-interactive while collection is closed', function () {
    $this->rota->update(['status' => 'published']);
    $member = pageMember($this->section);
    RotaDate::factory()->for($this->rota)->on(PortalTime::today()->format('Y-m-d'))->create();

    $html = availabilityHtml($this, $member);

    expect(wireClicks($html))->toBe(0)->and($html)->toContain('Collection closed')->toContain('is-locked');
});

it('makes nothing clickable for a viewer who is not a member', function () {
    $this->rota->update(['availability_open' => true, 'status' => 'published']);
    RotaDate::factory()->for($this->rota)->on(PortalTime::today()->format('Y-m-d'))->create();
    $viewer = User::factory()->create();
    Permission::findOrCreate('ViewAll:PortalSection', 'web');
    $viewer->givePermissionTo('ViewAll:PortalSection');

    expect(wireClicks(availabilityHtml($this, $viewer)))->toBe(0);
});

it('leaves dates mode clickable on every non-past section entry', function () {
    $today = PortalTime::today();
    pageEntry($this->section, $today->format('Y-m-d'), 'Today', '09:00');
    pageEntry($this->section, $today->format('Y-m-d'), 'Tonight', '19:00');
    if ($today->subDay()->month === $today->month) {
        pageEntry($this->section, $today->subDay()->format('Y-m-d'), 'Yesterday');
    }

    $html = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])->html();

    expect(wireClicks($html, 'toggleEntry'))->toBe(2)->and($html)->not->toContain('Tap a highlighted entry');
});

it('prefills the New entry date when opened from a day and creates the entry there', function () {
    $component = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->mountAction('newEntry', ['date' => $this->future])
        ->assertActionMounted('newEntry')
        ->assertSchemaStateSet(['date' => $this->future]);

    $component->setActionData(['title' => 'Picnic'])->callMountedAction()->assertNotified();

    $date = $this->rota->dates()->sole();
    expect($date->entry->date->format('Y-m-d'))->toBe($this->future)
        ->and($date->entry->owner_section_id)->toBe($this->section->id)
        ->and($date->entry->sections->pluck('id')->all())->toContain($this->section->id);
});

it('does not open the New entry form for a past day or for a non-manager', function () {
    $this->rota->update(['status' => 'published']);
    $past = PortalTime::today()->subDays(3)->format('Y-m-d');
    $entries = CalendarEntry::query()->count();

    $grid = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->mountAction('newEntry', ['date' => $past]);
    expect($grid->instance()->mountedActions)->toBe([]);
    $grid->callAction('newEntry', ['date' => $past, 'title' => 'Late']);

    $member = Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->mountAction('newEntry', ['date' => $this->future]);
    expect($member->instance()->mountedActions)->toBe([]);

    expect(CalendarEntry::query()->count())->toBe($entries)
        ->and($this->rota->dates()->count())->toBe(0);
});

it('offers add-entry buttons only to managers on non-past days', function () {
    $this->rota->update(['status' => 'published']);
    $past = PortalTime::today()->subDays(1)->format('Y-m-d');
    $label = 'Add entry on '.CarbonImmutable::parse($this->future)->format('l j F');
    $showFuture = fn ($grid) => CarbonImmutable::parse($this->future)->month === PortalTime::today()->month ? $grid : $grid->call('nextMonth');

    $showFuture(Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']))
        ->assertSeeHtml('aria-label="'.$label.'"');

    $showFuture(Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']))
        ->assertDontSeeHtml('aria-label="'.$label.'"');

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->assertDontSeeHtml('aria-label="Add entry on '.CarbonImmutable::parse($past)->format('l j F').'"');
});
