<?php

namespace Tests\Feature\Rota\RotaReviewTest;

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaReview;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaAnnouncementNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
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

function put(RotaDate $date, ?RotaRole $role, User|Person $who, ?string $note = null): void
{
    $personId = $who instanceof User ? $who->person_id : $who->id;
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'rota_role_id' => $role?->id, 'person_id' => $personId, 'note' => $note]);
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
    $html = review()->assertSeeHtml('<span class="portal-review__warn-text">No one on Keyboard</span>')->html();

    expect($html)->toMatch('#<span class="portal-review__warn"><svg.*?</svg>\s*<span class="portal-review__warn-text">No one on Keyboard</span>#s')
        ->and($html)->not->toContain('danger')
        ->and(substr_count($html, '<span class="portal-review__warn-text">No one on Keyboard</span>'))->toBe(1);

    review()->call('setView', 'agenda')->assertSeeHtml('<span class="portal-review__warn-text">No one on Keyboard</span>');
});

it('marks a date with nobody on a role-less rota', function () {
    $rota = Rota::factory()->for($this->section, 'section')->create();
    $empty = RotaDate::factory()->for($rota)->on(day(4), 'Empty one')->create();
    $full = RotaDate::factory()->for($rota)->on(day(5), 'Full one')->create();
    put($full, null, $this->pat);

    $html = Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $rota->id])->call('setView', 'agenda')->html();

    expect(substr_count($html, '<span class="portal-review__warn-text">No one on this date</span>'))->toBe(1);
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

it('offers silent Publish with Publish and notify in the menu when unpublished', function () {
    page()->assertActionVisible('publish')->assertActionVisible('publishAndNotify')
        ->assertActionHidden('publishChanges')->assertActionHidden('publishChangesAndNotify')
        ->assertActionHidden('unpublish')->assertActionHidden('unpublishFromMenu')->assertActionHidden('unpublishAndNotify');
});

it('offers silent Publish changes, with notify and Unpublish in the menu, when there are pending changes', function () {
    app(RotaPublisher::class)->publish($this->rota);
    put($this->d1, $this->keys, $this->olive);

    page()->assertActionHidden('publish')->assertActionHidden('publishAndNotify')
        ->assertActionVisible('publishChanges')->assertActionVisible('publishChangesAndNotify')
        ->assertActionVisible('unpublishFromMenu')->assertActionVisible('unpublishAndNotify')->assertActionHidden('unpublish');
});

it('offers silent Unpublish with Unpublish and notify in the menu when the published rota is up to date', function () {
    app(RotaPublisher::class)->publish($this->rota);

    page()->assertActionVisible('unpublish')->assertActionVisible('unpublishAndNotify')
        ->assertActionHidden('publish')->assertActionHidden('publishAndNotify')
        ->assertActionHidden('publishChanges')->assertActionHidden('publishChangesAndNotify')
        ->assertActionHidden('unpublishFromMenu');
});

it('says in the confirm who is told', function () {
    page()->mountAction('publish')->assertMountedActionModalSee('Nobody will be emailed or notified.');
    page()->mountAction('publishAndNotify')->assertMountedActionModalSee('Everyone assigned to a future date will be emailed.');

    app(RotaPublisher::class)->publish($this->rota, notify: false);
    put($this->d1, $this->keys, $this->olive);
    page()->mountAction('publishChanges')->assertMountedActionModalSee('Nobody will be emailed or notified.');
    page()->mountAction('publishChangesAndNotify')->assertMountedActionModalSee('People added or removed will be emailed.');
    page()->mountAction('unpublishFromMenu')->assertMountedActionModalSee('Nobody will be emailed or notified.');
    page()->mountAction('unpublishAndNotify')->assertMountedActionModalSee('Everyone assigned to a future date will be emailed.');
});

it('groups the publish buttons and puts the More menu after them', function () {
    $html = page()->html();

    expect($html)->toMatch('#<div class="fi-btn-group">.*?Publish.*?More publish options#s')
        ->and(strpos($html, 'aria-label="More"'))->toBeGreaterThan(strpos($html, 'aria-label="More publish options"'));
});

it('publishes silently by default, without sending the announcement', function () {
    page()->callAction('publish');

    $rota = $this->rota->fresh();
    expect($rota->isPublished())->toBeTrue()
        ->and($rota->publishedAssignments()->count())->toBe(5)
        ->and($rota->published_announcement)->toBeNull();
    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('publishes changes silently by default and absorbs them', function () {
    app(RotaPublisher::class)->publish($this->rota);
    Notification::fake();
    put($this->d1, $this->keys, $this->olive);

    page()->callAction('publishChanges');

    Notification::assertNothingSent();
    Mail::assertNothingSent();
    $rota = $this->rota->fresh();
    expect($rota->publishedAssignments()->where('person_id', $this->olive->person_id)->exists())->toBeTrue()
        ->and(app(RotaPublisher::class)->pendingChanges($rota)->isEmpty())->toBeTrue();

    app(RotaPublisher::class)->publishChanges($rota);
    Notification::assertNothingSent();
});

it('notifies with Publish and notify, but never sends the announcement', function () {
    page()->callAction('publishAndNotify');

    Notification::assertSentTo($this->pat, RotaPublishedNotification::class, fn ($n) => ! str_contains((string) $n->toMail($this->pat)->render(), 'Bring music'));
    Notification::assertSentTo($this->kim, RotaPublishedNotification::class);
    Notification::assertNotSentTo($this->olive, RotaPublishedNotification::class);
    Notification::assertNotSentTo($this->pat, RotaAnnouncementNotification::class);
    expect($this->rota->fresh()->published_announcement)->toBeNull();
});

it('notifies only affected people with Publish changes and notify', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);
    put($this->d1, $this->keys, $this->olive);

    page()->callAction('publishChangesAndNotify');

    Notification::assertSentTo($this->olive, RotaChangedNotification::class);
    Notification::assertNotSentTo($this->pat, RotaChangedNotification::class);
    Notification::assertNotSentTo($this->kim, RotaChangedNotification::class);
    Notification::assertNotSentTo($this->pat, RotaAnnouncementNotification::class);
});

it('unpublishes silently by default, from the button or the menu', function () {
    app(RotaPublisher::class)->publish($this->rota);
    Notification::fake();

    page()->callAction('unpublish');
    expect($this->rota->fresh()->isPublished())->toBeFalse();

    app(RotaPublisher::class)->publish($this->rota->fresh(), notify: false);
    put($this->d1, $this->keys, $this->olive);
    page()->callAction('unpublishFromMenu');

    expect($this->rota->fresh()->isPublished())->toBeFalse();
    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('tells assigned people with Unpublish and notify', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);

    page()->callAction('unpublishAndNotify');

    expect($this->rota->fresh()->isPublished())->toBeFalse();
    Notification::assertSentTo([$this->pat, $this->kim], RotaWithdrawnNotification::class);
    Notification::assertNotSentTo($this->olive, RotaWithdrawnNotification::class);
});

it('sends the announcement to account holders on the published rota only, and saves it', function () {
    $cara = Members::add($this->section, Person::factory()->create(['first_name' => 'Cara', 'last_name' => 'Guest', 'email' => 'cara@example.test']));
    put($this->d1, $this->keys, $cara);
    app(RotaPublisher::class)->publish($this->rota, notify: false);

    page()->set('announcementDraft', "Soundcheck at 9\nThanks")
        ->mountAction('sendAnnouncement')->assertMountedActionModalSee('Send to 2 people?')
        ->callMountedAction()->assertHasNoErrors();

    $rota = $this->rota->fresh();
    expect($rota->announcement)->toBe("Soundcheck at 9\nThanks")
        ->and($rota->published_announcement)->toBe("Soundcheck at 9\nThanks");
    Notification::assertSentToTimes($this->pat, RotaAnnouncementNotification::class, 1);
    Notification::assertSentTo($this->kim, RotaAnnouncementNotification::class, fn ($n) => $n->via($this->kim) === ['mail', 'database'] && $n->announcement === "Soundcheck at 9\nThanks");
    Notification::assertNotSentTo($this->olive, RotaAnnouncementNotification::class);
    Notification::assertNotSentTo($this->admin, RotaAnnouncementNotification::class);
    Notification::assertNotSentTo($cara, RotaAnnouncementNotification::class);
    expect(collect(Notification::sentNotifications())->keys()->all())->toBe([User::class]);
});

it('only sends the announcement after confirmation', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);

    page()->set('announcementDraft', 'Hello')->mountAction('sendAnnouncement');

    Notification::assertNothingSent();
    expect($this->rota->fresh()->published_announcement)->toBeNull();
});

it('disables Send announcement when the text is empty or nobody would be told', function () {
    page()->set('announcementDraft', 'Hello')->assertActionDisabled('sendAnnouncement');

    app(RotaPublisher::class)->publish($this->rota, notify: false);
    page()->set('announcementDraft', '   ')->assertActionDisabled('sendAnnouncement');
    page()->set('announcementDraft', 'Hello')->assertActionEnabled('sendAnnouncement');
});

it('validates the announcement length and sends nothing when too long', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);

    page()->set('announcementDraft', str_repeat('a', 1001))->callAction('sendAnnouncement')->assertHasErrors('announcementDraft');

    Notification::assertNothingSent();
    expect($this->rota->fresh()->published_announcement)->toBeNull();
});

it('shows the latest sent announcement on the Rota tab', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);
    page()->set('announcementDraft', 'Latest words')->callAction('sendAnnouncement');

    Livewire::actingAs($this->pat)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('tab', 'rota')->assertSee('Latest words');
});

it('lets no non-manager publish, send the announcement or see the review', function () {
    app(RotaPublisher::class)->publish($this->rota, notify: false);
    put($this->d1, $this->keys, $this->olive);
    Notification::fake();

    foreach (['publish', 'publishAndNotify', 'publishChanges', 'publishChangesAndNotify', 'unpublish', 'unpublishFromMenu', 'unpublishAndNotify', 'sendAnnouncement'] as $name) {
        page($this->pat)->set('announcementDraft', 'Hacked')->assertActionHidden($name)->call('mountAction', $name)->call('callMountedAction');
    }

    $rota = $this->rota->fresh();
    expect($rota->isPublished())->toBeTrue()
        ->and($rota->announcement)->toBe('Bring music')
        ->and($rota->published_announcement)->toBeNull()
        ->and(app(RotaPublisher::class)->pendingChanges($rota)->isEmpty())->toBeFalse();
    Notification::assertNothingSent();
    review($this->pat)->assertNotFound();
});

it('shows people as profile icons in the calendar and full names in the agenda', function () {
    review()->assertSeeHtml('title="Pat Player · brings kit"')
        ->assertSeeHtml('class="portal-person__name sr-only"');

    review()->call('setView', 'agenda')->assertDontSeeHtml('class="portal-person__name sr-only"')->assertSee('Pat Player');
});

it('groups the review agenda by month with one heading per month, in order', function () {
    RotaDate::factory()->for($this->rota)->on(day(40), 'Later service')->create();
    RotaDate::factory()->for($this->rota)->on(day(75), 'Much later service')->create();
    $months = collect([3, 10, 17, 40, 75])->map(fn ($n) => PortalTime::today()->addDays($n)->format('F Y'))->unique()->values()->all();

    $html = review()->call('setView', 'agenda')->html();
    preg_match_all('/<h3 class="portal-cal__month[^"]*"[^>]*>\s*([^<]+?)\s*<\/h3>/', $html, $m);

    expect($m[1])->toBe($months);
});

it('puts the role and the people in separate stackable parts in the review agenda', function () {
    review()->call('setView', 'agenda')
        ->assertSeeHtmlInOrder(['portal-rota-line', 'portal-review__role', 'Drums', 'portal-rota-line__people', 'Pat Player']);
});
