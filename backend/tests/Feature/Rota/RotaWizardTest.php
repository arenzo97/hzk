<?php

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaPublisher;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

function wizardUser(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function wizardViewer(): User
{
    Permission::findOrCreate('ViewAll:PortalSection', 'web');
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('ViewAll:PortalSection');

    return $viewer;
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Sunday rota']);
    $this->admin = wizardUser($this->section, PortalRole::Admin);
    $this->member = wizardUser($this->section);
    $this->params = ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id];
    $this->page = fn (User $user) => Livewire::actingAs($user)->test(RotaPage::class, $this->params);
});

function seedProgress($test): void
{
    $dates = collect([3, 10, 17])->map(fn (int $d) => RotaDate::factory()->for($test->rota)->on(PortalTime::today()->addDays($d)->format('Y-m-d'))->create());
    RotaDate::factory()->for($test->rota)->on(PortalTime::today()->subDays(7)->format('Y-m-d'))->create();
    $role = RotaRole::factory()->for($test->rota)->create(['name' => 'Lead', 'sort' => 1]);
    RotaRole::factory()->for($test->rota)->create(['name' => 'Keys', 'sort' => 2]);
    $test->rota->update(['availability_open' => true, 'availability_requested_at' => now()]);

    Answer::create(['rota_date_id' => $dates[0]->id, 'person_id' => $test->member->person_id, 'status' => AvailabilityStatus::Available, 'source' => 'portal']);
    RotaAssignment::create(['rota_date_id' => $dates[0]->id, 'person_id' => $test->member->person_id, 'rota_role_id' => $role->id]);
    RotaAssignment::create(['rota_date_id' => $dates[1]->id, 'person_id' => $test->admin->person_id, 'rota_role_id' => $role->id]);
}

it('shows managers the four-step bar with a status on each step', function () {
    seedProgress($this);

    ($this->page)($this->admin)->assertOk()
        ->assertSeeHtmlInOrder(['Dates', 'Availability', 'Build', 'Review &amp; publish'])
        ->assertSee('3 dates')
        ->assertSee('Collecting · 1 of 2 answered')
        ->assertSee('2 of 6 filled')
        ->assertSee('Draft')
        ->assertSee('portal-steps', false)
        ->assertDontSee('portal-rota-tabs', false);
});

it('describes empty, closed and published states', function () {
    $page = ($this->page)($this->admin);
    $page->assertSee('No dates yet')->assertSee('Not started')->assertSee('0 of 0 filled');

    $this->rota->update(['availability_requested_at' => now(), 'availability_open' => false, 'status' => 'published', 'published_at' => now()]);
    ($this->page)($this->admin)->assertSee('Closed')->assertSee('Published');
});

it('counts unavailable answers in unavailable-only mode', function () {
    seedProgress($this);
    $this->rota->update(['availability_mode' => AvailabilityMode::UnavailableOnly]);
    Answer::create(['rota_date_id' => $this->rota->dates()->from(PortalTime::today()->format('Y-m-d'))->first()->id, 'person_id' => $this->admin->person_id, 'status' => AvailabilityStatus::Unavailable, 'source' => 'portal']);

    ($this->page)($this->admin)->assertSee('Collecting · 1 marked unavailable');
});

it('counts dates with someone on a role-less rota', function () {
    $date = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(3)->format('Y-m-d'))->create();
    RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(10)->format('Y-m-d'))->create();
    RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $this->member->person_id, 'rota_role_id' => null]);

    ($this->page)($this->admin)->assertSee('1 of 2 filled');
});

it('says changes are waiting when the published rota differs from the draft', function () {
    seedProgress($this);
    app(RotaPublisher::class)->publish($this->rota->fresh(), false);
    RotaAssignment::query()->first()->delete();

    ($this->page)($this->admin)->assertSee('Changes waiting');
});

it('marks the current step with aria-current', function () {
    ($this->page)($this->admin)
        ->assertSeeHtml('aria-current="step"')
        ->call('selectTab', 'build')
        ->assertSeeHtmlInOrder(['portal-steps__step', 'portal-steps__step', 'aria-current="step"', 'Build']);
});

it('moves between steps with Next and Back', function () {
    ($this->page)($this->admin)
        ->assertSet('tab', 'calendar')
        ->assertSee('Next: Availability')->assertDontSee('Back: ')
        ->call('nextStep')->assertSet('tab', 'availability')
        ->call('nextStep')->assertSet('tab', 'build')
        ->call('nextStep')->assertSet('tab', 'publish')
        ->assertSee('Back: Build')->assertDontSee('Next: ')
        ->call('nextStep')->assertSet('tab', 'publish')
        ->call('previousStep')->assertSet('tab', 'build')
        ->call('previousStep')->call('previousStep')->assertSet('tab', 'calendar')
        ->call('previousStep')->assertSet('tab', 'calendar');
});

it('still lands on a step from the tab query string', function () {
    $this->actingAs($this->admin)->get(RotaPage::urlFor($this->section, $this->rota).'?tab=build')->assertOk();
    Livewire::withQueryParams(['tab' => 'build'])->actingAs($this->admin)->test(RotaPage::class, $this->params)
        ->assertSet('tab', 'build')->assertSee('Next: Review &amp; publish', false);
});

it('offers the published rota view only once published', function () {
    ($this->page)($this->admin)->assertDontSee('View published rota');

    $this->rota->update(['status' => 'published', 'published_at' => now()]);
    ($this->page)($this->admin)->assertSee('View published rota')
        ->call('selectTab', 'rota')->assertSet('tab', 'rota')->assertSee('Full rota')
        ->assertDontSee('aria-current="step"', false);
});

it('keeps the simple view for members', function () {
    $this->rota->update(['status' => 'published', 'published_at' => now(), 'availability_open' => true]);

    ($this->page)($this->member)->assertOk()
        ->assertSet('tab', 'availability')
        ->assertDontSee('portal-steps', false)
        ->assertSee('portal-rota-tabs', false)
        ->assertSee('Give your availability')
        ->assertDontSee('Next: ')
        ->call('nextStep')->assertSet('tab', 'availability');
});

it('shows ViewAll holders the steps read-only', function () {
    seedProgress($this);
    $this->rota->update(['status' => 'published', 'published_at' => now()]);
    $viewer = wizardViewer();

    $page = ($this->page)($viewer)->assertOk()
        ->assertSee('portal-steps', false)
        ->assertSee('3 dates')->assertSee('2 of 6 filled');

    $page->call('selectTab', 'calendar')->assertSet('tab', 'calendar')
        ->assertDontSee('toggleCollecting', false)->assertDontSee('Collect availability');
    $page->call('nextStep')->assertSet('tab', 'availability');
    $page->call('selectTab', 'build')->assertSet('tab', 'build')->assertSee('Only rota managers can build');
    $page->call('selectTab', 'publish')->assertSet('tab', 'publish')
        ->assertDontSee('Send announcement')->assertDontSee('Create share link')
        ->assertActionHidden('publish')->assertActionHidden('publishChanges')->assertActionHidden('unpublish')
        ->assertActionHidden('settings')->assertActionHidden('delete')->assertActionHidden('deleteAndNotify');
});

it('appends the current step to the breadcrumb for managers', function () {
    $page = ($this->page)($this->admin);
    $crumbs = $page->instance()->getBreadcrumbs();
    expect(array_values($crumbs))->toBe(['Home', $this->section->name, 'Rotas', 'Sunday rota', 'Dates']);
    expect(array_keys($crumbs)[3])->toBe(RotaPage::urlFor($this->section, $this->rota));

    $page->call('selectTab', 'build');
    expect(array_values($page->instance()->getBreadcrumbs()))->toBe(['Home', $this->section->name, 'Rotas', 'Sunday rota', 'Build']);
});

it('keeps the plain breadcrumb for members', function () {
    $this->rota->update(['status' => 'published', 'published_at' => now()]);
    expect(array_values(($this->page)($this->member)->instance()->getBreadcrumbs()))
        ->toBe(['Home', $this->section->name, 'Rotas', 'Sunday rota']);
});
