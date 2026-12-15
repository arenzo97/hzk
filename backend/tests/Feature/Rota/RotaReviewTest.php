<?php

namespace Tests\Feature\Rota\RotaReviewTest;

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaReview;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaAnnouncementNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaPublisher;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\Members;

function member(PortalSection $section, string $first, string $last, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create(['first_name' => $first, 'last_name' => $last, 'email' => strtolower($first).'@example.test']);
    Members::add($section, $user, $role);

    return $user;
}

function day(int $n): string
{
    return PortalTime::today()->addDays($n)->format('Y-m-d');
}

function put(RotaDate $date, ?RotaRole $role, User $user, ?string $note = null): void
{
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'rota_role_id' => $role?->id, 'person_id' => $user->person_id, 'note' => $note]);
}

function page(?User $as = null)
{
    return Livewire::actingAs($as ?? test()->admin)
        ->test(RotaPage::class, ['slug' => test()->section->slug, 'rota' => (string) test()->rota->id])
        ->set('tab', 'publish');
}

function review(?User $as = null)
{
    return Livewire::actingAs($as ?? test()->admin)->test(RotaReview::class, ['rotaId' => test()->rota->id]);
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    Notification::fake();
    Mail::fake();
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Band rota', 'announcement' => 'Bring music']);
    $this->drums = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums', 'sort' => 1]);
    $this->keys = RotaRole::factory()->for($this->rota)->create(['name' => 'Keyboard', 'sort' => 2]);
    $this->admin = member($this->section, 'Ann', 'Admin', PortalRole::Admin);
    $this->pat = member($this->section, 'Pat', 'Player');
    $this->kim = member($this->section, 'Kim', 'Keys');
    $this->olive = member($this->section, 'Olive', 'Other');
    $this->d1 = RotaDate::factory()->for($this->rota)->on(day(3), 'Morning service')->create();
    $this->d2 = RotaDate::factory()->for($this->rota)->on(day(10), 'Evening service')->create();
    $this->d3 = RotaDate::factory()->for($this->rota)->on(day(17), 'Night service')->create();
    put($this->d1, $this->drums, $this->pat, 'brings kit');
    put($this->d2, $this->drums, $this->pat);
    put($this->d3, $this->drums, $this->pat);
    put($this->d2, $this->keys, $this->kim);
    put($this->d3, $this->keys, $this->kim);
});

it('shows Calendar and Agenda tabs on the review, calendar first', function () {
    page()->assertSeeHtml('role="tablist"')
        ->assertSeeInOrder(['Calendar', 'Agenda'])
        ->assertSeeHtml('aria-selected="true"');

    review()->assertSet('view', 'calendar')->call('setView', 'agenda')->assertSet('view', 'agenda')
        ->call('setView', 'nonsense')->assertSet('view', 'agenda');
});

it('renders the draft names and roles in the calendar without edit controls', function () {
    $html = review()->assertSee('Morning service')->assertSee('Pat Player')->assertSee('Drums')->assertSee('brings kit')
        ->assertSee('Kim Keys')->html();

    expect($html)->not->toMatch('/wire:click="(assign|unassign|toggle)/')
        ->and($html)->not->toContain('mountAction');
});

it('renders the draft in the agenda, read only, with a show past toggle', function () {
    $past = RotaDate::factory()->for($this->rota)->on(day(-5), 'Old service')->create();
    put($past, $this->drums, $this->olive);

    $component = review()->call('setView', 'agenda')
        ->assertSeeInOrder(['Morning service', 'Evening service', 'Night service'])
        ->assertSee('Pat Player')->assertSee('Keyboard')
        ->assertDontSee('Old service');

    expect($component->html())->not->toMatch('/wire:click="(assign|unassign|toggle)/');

    $component->set('showPast', true)->assertSee('Old service')->assertSee('Olive Other');
});

it('opens the calendar on the month of the first upcoming rota date', function () {
    $later = PortalTime::today()->addMonths(3);
    $rota = Rota::factory()->for($this->section, 'section')->create();
    RotaDate::factory()->for($rota)->on($later->format('Y-m-d'), 'Far away')->create();

    Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $rota->id])
        ->assertSet('month', $later->month)->assertSet('year', $later->year)
        ->assertSee('Far away');
});

it('marks a date with a missing role by a muted warning, not danger', function () {
    $html = review()->assertSeeHtml('aria-label="No one on Keyboard"')->html();

    expect($html)->toMatch('#<span class="portal-review__warn" role="img" aria-label="No one on Keyboard" title="No one on Keyboard"><svg#')
        ->and($html)->not->toContain('danger')
        ->and(substr_count($html, 'aria-label="No one on Keyboard"'))->toBe(1);

    review()->call('setView', 'agenda')->assertSeeHtml('aria-label="No one on Keyboard"');
});

it('marks a date with nobody on a role-less rota', function () {
    $rota = Rota::factory()->for($this->section, 'section')->create();
    $empty = RotaDate::factory()->for($rota)->on(day(4), 'Empty one')->create();
    $full = RotaDate::factory()->for($rota)->on(day(5), 'Full one')->create();
    put($full, null, $this->pat);

    $html = Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $rota->id])->call('setView', 'agenda')->html();

    expect(substr_count($html, 'aria-label="No one on this date"'))->toBe(1);
});

it('charts assignments per person with zeros and an accessible table', function () {
    $component = page()->assertSee('Assignments per person')
        ->assertSeeHtml('data-chart="per-person"')
        ->assertSeeInOrder(['Pat Player', 'Kim Keys']);

    $html = $component->html();
    expect($html)->toMatch('#<th scope="row">Pat Player</th>\s*<td>3</td>#')
        ->and($html)->toMatch('#<th scope="row">Kim Keys</th>\s*<td>2</td>#')
        ->and($html)->toMatch('#<th scope="row">Olive Other</th>\s*<td>0</td>#');
});

it('charts roles filled per upcoming date', function () {
    $html = page()->assertSee('Roles filled per date')->assertSeeHtml('data-chart="per-date"')->html();

    expect($html)->toContain('1/2')->and($html)->toContain('2/2');
});

it('drops the old stats wall', function () {
    page()->assertDontSee('Unfilled roles')->assertDontSee('Not on the rota');
});

it('offers Publish with a silent option when unpublished', function () {
    page()->assertActionVisible('publish')->assertActionVisible('publishSilently')
        ->assertActionHidden('publishChanges')->assertActionHidden('publishChangesSilently')
        ->assertActionHidden('unpublish')->assertActionHidden('unpublishFromMenu');
});

it('offers Publish changes, silent and Unpublish when there are pending changes', function () {
    app(RotaPublisher::class)->publish($this->rota);
    put($this->d1, $this->keys, $this->olive);

    page()->assertActionHidden('publish')->assertActionHidden('publishSilently')
        ->assertActionVisible('publishChanges')->assertActionVisible('publishChangesSilently')
        ->assertActionVisible('unpublishFromMenu')->assertActionHidden('unpublish');
});

it('offers only Unpublish when the published rota is up to date', function () {
    app(RotaPublisher::class)->publish($this->rota);

    page()->assertActionVisible('unpublish')
        ->assertActionHidden('publish')->assertActionHidden('publishSilently')
        ->assertActionHidden('publishChanges')->assertActionHidden('publishChangesSilently')
        ->assertActionHidden('unpublishFromMenu');
});

it('publishes without notifications but updates the snapshot', function () {
    page()->callAction('publishSilently');

    $rota = $this->rota->fresh();
    expect($rota->isPublished())->toBeTrue()
        ->and($rota->publishedAssignments()->count())->toBe(5)
        ->and($rota->published_announcement)->toBe('Bring music');
    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('publishes changes without notifications and absorbs them', function () {
    app(RotaPublisher::class)->publish($this->rota);
    Notification::fake();
    put($this->d1, $this->keys, $this->olive);
    $this->rota->update(['announcement' => 'New words']);

    page()->callAction('publishChangesSilently');

    Notification::assertNothingSent();
    Mail::assertNothingSent();
    $rota = $this->rota->fresh();
    expect($rota->publishedAssignments()->where('person_id', $this->olive->person_id)->exists())->toBeTrue()
        ->and($rota->published_announcement)->toBe('New words')
        ->and(app(RotaPublisher::class)->pendingChanges($rota)->isEmpty())->toBeTrue();

    app(RotaPublisher::class)->publishChanges($rota);
    Notification::assertNothingSent();
});

it('still notifies on a normal publish and publish changes', function () {
    page()->callAction('publish');
    Notification::assertSentTo($this->pat, RotaPublishedNotification::class);
    Notification::assertSentTo($this->pat, RotaAnnouncementNotification::class);

    put($this->d1, $this->keys, $this->olive);
    page()->callAction('publishChanges');
    Notification::assertSentTo($this->olive, RotaChangedNotification::class);
});

it('unpublishes from the menu when there are pending changes', function () {
    app(RotaPublisher::class)->publish($this->rota);
    put($this->d1, $this->keys, $this->olive);

    page()->callAction('unpublishFromMenu');

    expect($this->rota->fresh()->isPublished())->toBeFalse();
});

it('lets no non-manager publish, publish silently or see the review', function () {
    app(RotaPublisher::class)->publish($this->rota);
    put($this->d1, $this->keys, $this->olive);
    Notification::fake();

    foreach (['publish', 'publishSilently', 'publishChanges', 'publishChangesSilently', 'unpublish', 'unpublishFromMenu'] as $name) {
        page($this->pat)->assertActionHidden($name)->call('mountAction', $name)->call('callMountedAction');
    }

    expect($this->rota->fresh()->isPublished())->toBeTrue()
        ->and(app(RotaPublisher::class)->pendingChanges($this->rota->fresh())->isEmpty())->toBeFalse();
    Notification::assertNothingSent();
    review($this->pat)->assertNotFound();
});

it('shows people as profile icons in the calendar and full names in the agenda', function () {
    review()->assertSeeHtml('title="Pat Player · brings kit"')
        ->assertSeeHtml('class="portal-person__name sr-only"');

    review()->call('setView', 'agenda')->assertDontSeeHtml('class="portal-person__name sr-only"')->assertSee('Pat Player');
});
