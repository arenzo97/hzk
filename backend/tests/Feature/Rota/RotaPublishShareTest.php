<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Filament\Portal\Pages\SectionRotasPage;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\Members;

const PS_HOST = 'http://portal.hzk.test';

function psMember(PortalSection $section, PortalRole $role = PortalRole::Member, array $attrs = []): User
{
    $user = User::factory()->create($attrs);
    Members::add($section, $user, $role);

    return $user;
}

function psAssign(Rota $rota, RotaRole $role, User $user, string $date, ?string $label = null): RotaAssignment
{
    $d = $rota->dates()->get()->first(fn (RotaDate $d) => $d->date->format('Y-m-d') === $date)
        ?? RotaDate::factory()->for($rota)->on($date, $label)->create();

    return RotaAssignment::query()->create(['rota_date_id' => $d->id, 'rota_role_id' => $role->id, 'person_id' => $user->person_id]);
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Band rota', 'description' => 'Sunday band']);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums']);
    $this->admin = psMember($this->section, PortalRole::Admin);
    $this->player = psMember($this->section, PortalRole::Member, ['first_name' => 'Pat', 'last_name' => 'Player', 'email' => 'pat@example.test']);
    $this->future = PortalTime::today()->addDays(10)->format('Y-m-d');
});

function psPage()
{
    return Livewire::actingAs(test()->admin)
        ->test(RotaPage::class, ['slug' => test()->section->slug, 'rota' => (string) test()->rota->id])
        ->set('tab', 'publish');
}

it('publishes through the page and notifies assigned people', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future, 'Easter');

    psPage()->callAction('publish')->assertHasNoActionErrors();

    expect($this->rota->fresh()->isPublished())->toBeTrue();
    Notification::assertSentTo($this->player, RotaPublishedNotification::class);
});

it('lists the pending changes and publishes them', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future);
    app(RotaPublisher::class)->publish($this->rota);
    $other = psMember($this->section, PortalRole::Member, ['first_name' => 'Olive', 'last_name' => 'Other']);
    psAssign($this->rota, $this->role, $other, PortalTime::today()->addDays(11)->format('Y-m-d'));

    psPage()->assertSee('Olive Other')->assertSee('Publish changes')->callAction('publishChanges');

    Notification::assertSentTo($other, RotaChangedNotification::class);
});

it('hides publish changes when nothing changed', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future);
    app(RotaPublisher::class)->publish($this->rota);

    psPage()->assertActionHidden('publishChanges')->assertActionVisible('unpublish');
});

it('unpublishes and deletes with withdrawn emails', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future);
    app(RotaPublisher::class)->publish($this->rota);
    $share = app(PublicShares::class)->create($this->rota, $this->admin);

    psPage()->callAction('unpublish');
    Notification::assertSentTo($this->player, RotaWithdrawnNotification::class);
    expect($this->rota->fresh()->isPublished())->toBeFalse();
    $this->get(PS_HOST.'/share/'.$share->token)->assertNotFound();

    app(RotaPublisher::class)->publish($this->rota->fresh());
    psPage()->callAction('delete')->assertRedirect();
    expect(Rota::query()->whereKey($this->rota->id)->exists())->toBeFalse();
    $this->get(PS_HOST.'/share/'.$share->token)->assertNotFound();
});

it('creates, regenerates and revokes the share link', function () {
    app(RotaPublisher::class)->publish($this->rota);

    psPage()->callAction('createShare');
    $first = app(PublicShares::class)->activeFor($this->rota);
    expect($first)->not->toBeNull();

    psPage()->assertSee('/share/'.$first->token)->callAction('regenerateShare');
    $second = app(PublicShares::class)->activeFor($this->rota);
    expect($second->token)->not->toBe($first->token);
    $this->get(PS_HOST.'/share/'.$first->token)->assertNotFound();
    $this->get(PS_HOST.'/share/'.$second->token)->assertOk();

    psPage()->callAction('revokeShare');
    expect(app(PublicShares::class)->activeFor($this->rota))->toBeNull();
    $this->get(PS_HOST.'/share/'.$second->token)->assertNotFound();
});

it('renames the tab and moves delete into the header menu with confirmation', function () {
    psPage()->assertSee('Review &amp; publish', false)->assertDontSee('Publish &amp; share', false);

    $page = Livewire::actingAs($this->admin)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id]);
    $page->set('tab', 'build')->assertActionVisible('delete');
    $page->callAction('delete')->assertRedirect(SectionRotasPage::getUrl(['slug' => $this->section->slug]));
    expect(Rota::query()->whereKey($this->rota->id)->exists())->toBeFalse();
});

it('gives a non-manager no delete', function () {
    app(RotaPublisher::class)->publish($this->rota);
    $component = Livewire::actingAs($this->player)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id]);
    $component->assertActionHidden('delete');
    $component->call('mountAction', 'delete')->call('callMountedAction');
    expect(Rota::query()->whereKey($this->rota->id)->exists())->toBeTrue();
});

it('gives a non-manager no publish or share actions', function () {
    app(RotaPublisher::class)->publish($this->rota);
    $component = Livewire::actingAs($this->player)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('tab', 'publish');

    expect($component->get('tab'))->not->toBe('publish');
    $component->assertDontSee('Unpublish')->assertDontSee('Publish changes');
    $component->call('mountAction', 'unpublish')->call('callMountedAction');
    expect($this->rota->fresh()->isPublished())->toBeTrue();
});

it('shows a member the snapshot, not later draft edits', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future, 'Easter');
    app(RotaPublisher::class)->publish($this->rota);
    $late = psMember($this->section, PortalRole::Member, ['first_name' => 'Late', 'last_name' => 'Addition']);
    psAssign($this->rota, $this->role, $late, PortalTime::today()->addDays(12)->format('Y-m-d'));

    $this->actingAs($this->player)->get(PS_HOST.'/sections/'.$this->section->slug.'/rotas/'.$this->rota->id)
        ->assertOk()->assertSee('Your dates')->assertSee('Pat Player')->assertSee('Easter')->assertDontSee('Late Addition');
});

it('hides the rota tab from a member while it is a draft', function () {
    $this->rota->update(['availability_open' => true]);
    $this->actingAs($this->player)->get(PS_HOST.'/sections/'.$this->section->slug.'/rotas/'.$this->rota->id)
        ->assertOk()->assertDontSee('Your dates');
});

it('renders the share page with names and labels, no emails, noindex', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future, 'Easter');
    app(RotaPublisher::class)->publish($this->rota);
    $share = app(PublicShares::class)->create($this->rota, $this->admin);

    $response = $this->get(PS_HOST.'/share/'.$share->token)->assertOk()
        ->assertSee('Band rota')->assertSee('Sunday band')->assertSee('Pat Player')->assertSee('Easter')->assertSee('Drums')
        ->assertSee('noindex', false)
        ->assertSee('css/portal.css?v=', false);
    expect($response->getContent())->not->toContain('@')->not->toContain('/sections/');
});

it('404s the share page for drafts, inactive sections and unknown tokens', function () {
    $share = app(PublicShares::class)->create($this->rota, $this->admin);
    $this->get(PS_HOST.'/share/'.$share->token)->assertNotFound();

    app(RotaPublisher::class)->publish($this->rota);
    $this->get(PS_HOST.'/share/'.$share->token)->assertOk();

    $this->section->update(['is_active' => false]);
    $this->get(PS_HOST.'/share/'.$share->token)->assertNotFound();
    $this->get(PS_HOST.'/share/nope')->assertNotFound();
});

it('saves the announcement draft from the publish tab, managers only', function () {
    psPage()->set('announcementDraft', 'Soundcheck at 9')->call('saveAnnouncement');
    expect($this->rota->fresh()->announcement)->toBe('Soundcheck at 9');

    Livewire::actingAs($this->player)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('announcementDraft', 'Hacked')->call('saveAnnouncement');
    expect($this->rota->fresh()->announcement)->toBe('Soundcheck at 9');

    psPage()->set('announcementDraft', str_repeat('a', 1001))->call('saveAnnouncement')->assertHasErrors('announcementDraft');
});

it('shows only the published announcement to members and on the share page, escaped', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future);
    app(RotaPublisher::class)->setAnnouncement($this->rota, '<i>Draft one</i>');
    app(RotaPublisher::class)->publish($this->rota->fresh());
    app(RotaPublisher::class)->setAnnouncement($this->rota, 'Secret draft');
    $share = app(PublicShares::class)->create($this->rota, $this->admin);

    $this->actingAs($this->player)->get(PS_HOST.'/sections/'.$this->section->slug.'/rotas/'.$this->rota->id)
        ->assertOk()->assertSee('&lt;i&gt;Draft one&lt;/i&gt;', false)->assertDontSee('Secret draft');
    $this->get(PS_HOST.'/share/'.$share->token)
        ->assertOk()->assertSee('&lt;i&gt;Draft one&lt;/i&gt;', false)->assertDontSee('Secret draft');
});

it('lists an announcement change in the review preview', function () {
    psAssign($this->rota, $this->role, $this->player, $this->future);
    app(RotaPublisher::class)->publish($this->rota);
    app(RotaPublisher::class)->setAnnouncement($this->rota, 'New');

    psPage()->assertSee('Announcement updated');
});

it('renders the notification bell for a member', function () {
    $this->actingAs($this->player)->get(PS_HOST.'/')->assertOk()->assertSee('fi-topbar-database-notifications-btn', false);
});
