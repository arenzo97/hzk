<?php

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaAvailabilityTable;
use App\Livewire\Portal\RotaMonthGrid;
use App\Mail\RotaMailLines;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\User;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Portal\PortalTime;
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

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->future = PortalTime::today()->addDays(10)->format('Y-m-d');
});

it('lets a manager add and remove a date by clicking', function () {
    $grid = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates']);

    $grid->call('clickDay', $this->future);
    expect($this->rota->dates()->count())->toBe(1);

    $grid->call('clickDay', $this->future);
    expect($this->rota->dates()->count())->toBe(0);
});

it('refuses a member clicking in dates mode', function () {
    $this->rota->update(['availability_open' => true]);
    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('clickDay', $this->future)
        ->assertForbidden();

    expect($this->rota->dates()->count())->toBe(0);
});

it('lets a member cycle availability', function () {
    $this->rota->update(['availability_open' => true]);
    $date = RotaDate::factory()->for($this->rota)->create(['date' => $this->future]);
    $member = pageMember($this->section);

    $grid = Livewire::actingAs($member)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability']);

    $grid->call('clickDay', $this->future);
    expect(Answer::where('person_id', $member->person_id)->first()->status)->toBe(AvailabilityStatus::Available);

    $grid->call('clickDay', $this->future);
    expect(Answer::where('person_id', $member->person_id)->first()->status)->toBe(AvailabilityStatus::Unavailable);

    $grid->call('clickDay', $this->future);
    expect(Answer::count())->toBe(0);
});

it('answers a past day with a friendly notification', function () {
    $past = PortalTime::today()->subDays(2)->format('Y-m-d');

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('clickDay', $past)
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

it('adds every Sunday in a range through the repeat modal', function () {
    $from = PortalTime::today();
    $to = $from->addDays(27);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('repeat', ['weekday' => 7, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')])
        ->assertNotified();

    expect($this->rota->dates()->count())->toBe(4)
        ->and($this->rota->dates->every(fn ($d) => $d->date->dayOfWeekIso === 7))->toBeTrue();
});

it('edits a date label and notes', function () {
    $date = RotaDate::factory()->for($this->rota)->create(['date' => $this->future]);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->callAction('editDate', ['label' => 'Easter', 'notes' => 'Early'], ['dateId' => $date->id]);

    expect($date->fresh()->label)->toBe('Easter')->and($date->fresh()->notes)->toBe('Early');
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
    $date = RotaDate::factory()->for($this->rota)->create(['date' => $this->future]);
    $member = pageMember($this->section);
    $member->person->update(['first_name' => 'Zed', 'last_name' => 'Member']);
    Answer::create(['rota_date_id' => $date->id, 'person_id' => $member->person_id, 'status' => AvailabilityStatus::Unavailable]);

    Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])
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
        ->assertOk()->assertSee('Calendar')->assertSee('Availability');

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
    $past = PortalTime::today()->subDays(3)->format('Y-m-d');
    RotaDate::factory()->for($this->rota)->create(['date' => $past]);

    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('clickDay', $past)->assertOk()->assertNotified();

    expect(Answer::count())->toBe(0);
});

it('refuses availability while collection is closed with a notification', function () {
    $this->rota->update(['status' => 'published']);
    RotaDate::factory()->for($this->rota)->create(['date' => $this->future]);

    Livewire::actingAs(pageMember($this->section))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('clickDay', $this->future)->assertOk()->assertNotified();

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

function wireClicks(string $html): int
{
    return substr_count($html, 'wire:click="clickDay(');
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
    foreach ($upcoming as $d) {
        RotaDate::create(['rota_id' => $this->rota->id, 'date' => $d]);
    }
    $past = $today->subDays(1);
    if ($past->month === $today->month) {
        RotaDate::create(['rota_id' => $this->rota->id, 'date' => $past->format('Y-m-d')]);
    }

    $html = availabilityHtml($this, pageMember($this->section));

    expect(wireClicks($html))->toBe(count($upcoming));
    foreach ($upcoming as $d) {
        expect($html)->toContain("clickDay('{$d}')");
    }
    expect($html)->toContain('Tap a highlighted date to set your availability');
});

it('locks past rota dates and shows their answer without a button', function () {
    $this->rota->update(['availability_open' => true]);
    $member = pageMember($this->section);
    $past = PortalTime::today()->subDays(2);
    $date = RotaDate::create(['rota_id' => $this->rota->id, 'date' => $past->format('Y-m-d')]);
    Answer::create(['rota_date_id' => $date->id, 'person_id' => $member->person_id, 'status' => AvailabilityStatus::Available]);

    $html = availabilityHtml($this, $member);

    expect(wireClicks($html))->toBe(0)
        ->and($html)->toContain('Past date')->toContain('Available')->toContain('is-locked');
});

it('makes every rota date non-interactive while collection is closed', function () {
    $this->rota->update(['status' => 'published']);
    $member = pageMember($this->section);
    RotaDate::create(['rota_id' => $this->rota->id, 'date' => PortalTime::today()->format('Y-m-d')]);

    $html = availabilityHtml($this, $member);

    expect(wireClicks($html))->toBe(0)->and($html)->toContain('Collection closed')->toContain('is-locked');
});

it('makes nothing clickable for a viewer who is not a member', function () {
    $this->rota->update(['availability_open' => true, 'status' => 'published']);
    RotaDate::create(['rota_id' => $this->rota->id, 'date' => PortalTime::today()->format('Y-m-d')]);
    $viewer = User::factory()->create();
    Permission::findOrCreate('ViewAll:PortalSection', 'web');
    $viewer->givePermissionTo('ViewAll:PortalSection');

    expect(wireClicks(availabilityHtml($this, $viewer)))->toBe(0);
});

it('leaves dates mode clickable on every non-past day', function () {
    $html = Livewire::actingAs(pageMember($this->section, PortalRole::Admin))
        ->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])->html();

    expect(wireClicks($html))->toBeGreaterThan(20)->and($html)->not->toContain('Tap a highlighted date');
});
