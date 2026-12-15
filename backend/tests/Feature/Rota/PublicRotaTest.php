<?php

namespace Tests\Feature\Rota\PublicRotaTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\PublicRota;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\Members;

const PR_HOST = 'http://portal.hzk.test';

function prUser(PortalSection $section, PortalRole $role = PortalRole::Member, array $attrs = []): User
{
    $user = User::factory()->create($attrs);
    Members::add($section, $user, $role);

    return $user;
}

function prGuest(PortalSection $section, string $first, string $last, array $attrs = [], array $tags = []): Person
{
    return Members::add($section, Person::factory()->create(['first_name' => $first, 'last_name' => $last] + $attrs), PortalRole::Member, $tags);
}

function prPage(?string $token = null)
{
    return Livewire::test(PublicRota::class, ['token' => $token ?? test()->token]);
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Band rota', 'availability_open' => true]);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums']);
    $this->admin = prUser($this->section, PortalRole::Admin, ['first_name' => 'Ada', 'last_name' => 'Admin']);
    $this->holder = prUser($this->section, PortalRole::Member, ['first_name' => 'Hal', 'last_name' => 'Holder', 'email' => 'hal@example.test']);
    $this->guest = prGuest($this->section, 'Gina', 'Guest', ['email' => 'gina@example.test', 'phone' => '07700900123'], ['secret-tag']);
    $this->date = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(3)->format('Y-m-d'), 'Easter')->create();
    $this->share = app(PublicShares::class)->create($this->rota, $this->admin, 'public_rota');
    $this->token = $this->share->token;
});

it('the picker lists only account-less members of the section', function () {
    $other = PortalSection::factory()->create();
    prGuest($other, 'Otto', 'Outsider');

    $this->get(PR_HOST.'/r/'.$this->token)->assertOk()
        ->assertSee('Who are you?')
        ->assertSee('Gina Guest')
        ->assertDontSee('Hal Holder')
        ->assertDontSee('Ada Admin')
        ->assertDontSee('Otto Outsider')
        ->assertSee('Have an account? Sign in')
        ->assertSee(RotaPage::urlFor($this->section, $this->rota), false)
        ->assertSee('noindex', false);
});

it('picking an account holder or a person from another section 404s', function () {
    $outsider = prGuest(PortalSection::factory()->create(), 'Otto', 'Outsider');

    prPage()->call('pick', $this->holder->person_id)->assertNotFound();
    prPage()->call('pick', $outsider->id)->assertNotFound();
    prPage()->call('pick', 999999)->assertNotFound();
    prPage()->call('pick', $this->guest->id)->assertOk()->assertSet('personId', $this->guest->id);
});

it('does not let the client set the person or the token', function () {
    expect(fn () => prPage()->set('personId', $this->holder->person_id))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => prPage()->set('token', 'other'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('clicking a date cycles Not set, Available, Unavailable, Not set and saves with source public_link', function () {
    $page = prPage()->call('pick', $this->guest->id)->assertSee('Easter');

    $page->call('cycle', $this->date->id)->assertSet('notice', null);
    $answer = Answer::query()->where('person_id', $this->guest->id)->sole();
    expect($answer->status)->toBe(AvailabilityStatus::Available)->and($answer->source)->toBe('public_link');

    $page->call('cycle', $this->date->id);
    expect(Answer::query()->sole()->status)->toBe(AvailabilityStatus::Unavailable)->and(Answer::query()->sole()->source)->toBe('public_link');

    $page->call('cycle', $this->date->id);
    expect(Answer::query()->count())->toBe(0);

    app(RotaAvailability::class)->set($this->date, $this->holder->person, AvailabilityStatus::Available);
    expect(Answer::query()->sole()->source)->toBe('portal');
});

it('cannot cycle when the rota isn\'t collecting, for past dates, another rota\'s date or without picking', function () {
    $past = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->subDays(3)->format('Y-m-d'))->create();
    $otherRota = Rota::factory()->for($this->section, 'section')->create(['availability_open' => true]);
    $otherDate = RotaDate::factory()->for($otherRota)->on(PortalTime::today()->addDays(4)->format('Y-m-d'))->create();

    $page = prPage()->call('pick', $this->guest->id);
    $page->call('cycle', $past->id)->assertSet('notice', 'Availability cannot be changed for a past date.');
    $page->call('cycle', $otherDate->id)->assertSet('notice', 'That date is not on this rota.');
    expect(Answer::query()->count())->toBe(0);

    $this->rota->update(['availability_open' => false]);
    $page->call('cycle', $this->date->id);
    expect(Answer::query()->count())->toBe(0);

    prPage()->call('cycle', $this->date->id)->assertNotFound();
    expect(Answer::query()->count())->toBe(0);
});

it('the availability grid uses the member calendar markup', function () {
    $past = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->subDays(1)->format('Y-m-d'), 'Gone')->create();
    Answer::query()->create(['rota_date_id' => $this->date->id, 'person_id' => $this->guest->id, 'status' => AvailabilityStatus::Unavailable]);

    $page = prPage()->call('pick', $this->guest->id)->set('year', $this->date->date->year)->set('month', $this->date->date->month);

    $page->assertSeeHtml('class="portal-month__grid portal-month__grid--list"')
        ->assertSeeHtml('wire:click="cycle('.$this->date->id.')"')
        ->assertSeeHtml('portal-month__chip is-on is-answerable')
        ->assertSeeHtml('portal-month__badge is-no')
        ->assertSee('Each tap cycles: available, unavailable, no answer.')
        ->assertDontSeeHtml('setAvailability')
        ->assertDontSeeHtml('portal-public__choices');

    $page->set('year', $past->date->year)->set('month', $past->date->month)
        ->assertSeeHtml('portal-month__chip is-on is-locked')
        ->assertSee('Past date')
        ->assertDontSeeHtml('wire:click="cycle('.$past->id.')"');

    $this->rota->update(['availability_open' => false]);
    prPage()->call('pick', $this->guest->id)->set('year', $this->date->date->year)->set('month', $this->date->date->month)
        ->assertSee('Availability is not being collected right now.')
        ->assertSee('Collection closed')
        ->assertDontSeeHtml('wire:click="cycle(');
});

it('the rota view shows only the published version', function () {
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $this->guest->id]);
    app(RotaPublisher::class)->publish($this->rota);
    $draftOnly = prGuest($this->section, 'Dora', 'Draft');
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $draftOnly->id]);

    prPage()->call('pick', $this->guest->id)
        ->assertSeeHtml('portal-rota-person is-me')
        ->assertSeeInOrder(['Your dates', 'Easter', '(Drums)', 'Full rota', 'Drums', 'Gina Guest'])
        ->assertDontSeeHtml('>Dora Draft<');
});

it('the published view matches the member view and highlights only the picked person', function () {
    $other = prGuest($this->section, 'Ollie', 'Other');
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $other->id]);
    app(RotaPublisher::class)->publish($this->rota);
    $this->rota->update(['published_announcement' => 'Bring snacks']);

    $html = prPage()->call('pick', $this->guest->id)
        ->assertSeeInOrder(['Announcement', 'Bring snacks', 'Your dates', 'You are not on the rota for any upcoming date.', 'Full rota', 'Ollie Other'])
        ->html();

    expect(substr_count($html, 'is-me'))->toBe(0)->and($html)->toContain('portal-rota-table');
});

it('the page shows no emails, phones or tags', function () {
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $this->holder->person_id]);
    app(RotaPublisher::class)->publish($this->rota);

    $html = $this->get(PR_HOST.'/r/'.$this->token)->assertOk()->getContent();
    $picked = prPage()->call('pick', $this->guest->id)->html();

    foreach ([$html, $picked] as $page) {
        expect($page)->not->toContain('gina@example.test')->not->toContain('hal@example.test')
            ->not->toContain($this->admin->email)->not->toContain('07700900123')->not->toContain('secret-tag');
    }
});

it('revoked or unknown token 404s', function () {
    $this->get(PR_HOST.'/r/nope')->assertNotFound();

    $view = app(PublicShares::class)->create($this->rota, $this->admin);
    $this->get(PR_HOST.'/r/'.$view->token)->assertNotFound();

    $page = prPage()->call('pick', $this->guest->id);
    app(PublicShares::class)->revoke($this->share);
    $this->get(PR_HOST.'/r/'.$this->token)->assertNotFound();
    $page->call('cycle', $this->date->id)->assertNotFound();
    expect(Answer::query()->count())->toBe(0);
});

it('404s when the section is inactive', function () {
    $this->section->update(['is_active' => false]);
    $this->get(PR_HOST.'/r/'.$this->token)->assertNotFound();
});

it('a revisit starts at the picker', function () {
    prPage()->call('pick', $this->guest->id)->assertDontSee('Who are you?')->call('back')->assertSet('personId', null)->assertSee('Who are you?');

    $this->get(PR_HOST.'/r/'.$this->token)->assertOk()->assertSee('Who are you?');
    prPage()->assertSet('personId', null)->assertSee('Who are you?');
});

it('the view share and the public rota link are revoked independently', function () {
    app(RotaPublisher::class)->publish($this->rota);
    $shares = app(PublicShares::class);
    $view = $shares->create($this->rota, $this->admin);

    expect($view->id)->not->toBe($this->share->id)
        ->and($shares->activeFor($this->rota)->id)->toBe($view->id)
        ->and($shares->activeFor($this->rota, 'public_rota')->id)->toBe($this->share->id)
        ->and($shares->resolve($this->token))->toBeNull()
        ->and($shares->resolve($view->token, 'public_rota'))->toBeNull();

    $this->get(PR_HOST.'/share/'.$this->token)->assertNotFound();
    $shares->revoke($view);
    $this->get(PR_HOST.'/r/'.$this->token)->assertOk();

    $view = $shares->create($this->rota, $this->admin);
    $shares->revoke($this->share);
    $this->get(PR_HOST.'/share/'.$view->token)->assertOk();
    $this->get(PR_HOST.'/r/'.$this->token)->assertNotFound();
});

it('the Availability step shows managers the public link card with steps and turns the link on and off', function () {
    app(PublicShares::class)->revoke($this->share);
    $page = fn () => Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])->set('tab', 'availability');

    $page()->assertSee('Share with people without an account')->assertSee('Turn on the public link.')
        ->assertSee('Anyone with the link can answer for anyone on the list')
        ->assertActionVisible('turnOnPublicLink')->assertActionHidden('turnOffPublicLink')->callAction('turnOnPublicLink');
    $share = app(PublicShares::class)->activeFor($this->rota, 'public_rota');
    expect($share)->not->toBeNull()->and(app(PublicShares::class)->activeFor($this->rota))->toBeNull();

    $page()->assertActionHidden('turnOnPublicLink')->assertActionVisible('turnOffPublicLink')
        ->assertSeeHtml('/r/'.$share->token)->assertSee('Copy link')
        ->callAction('turnOffPublicLink');
    expect(app(PublicShares::class)->activeFor($this->rota, 'public_rota'))->toBeNull();
});

it('hides the public link card from members and refuses the actions', function () {
    app(PublicShares::class)->revoke($this->share);
    $page = Livewire::actingAs($this->holder)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])->set('tab', 'availability');

    $page->assertDontSee('Share with people without an account')->assertDontSee('Turn on the public link.')
        ->assertActionHidden('turnOnPublicLink');
    try {
        $page->callAction('turnOnPublicLink');
    } catch (\Throwable) {
    }
    expect(app(PublicShares::class)->activeFor($this->rota, 'public_rota'))->toBeNull();
});

it('the More menu no longer carries the public link items', function () {
    Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->assertDontSee('Make public')->assertDontSee('Copy public link')->assertDontSee('Turn off public link');
});

it('the builder marks public-link availability', function () {
    $other = prGuest($this->section, 'Ollie', 'Other');
    app(RotaAvailability::class)->set($this->date, $this->guest, AvailabilityStatus::Available, 'public_link');
    app(RotaAvailability::class)->set($this->date, $other, AvailabilityStatus::Available);

    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->html();

    expect(substr_count($html, 'class="portal-build__public"'))->toBe(1)
        ->and($html)->toContain('Given through the public link');
});

it('account-less people are never notified, even when the rota is public', function () {
    RotaAssignment::query()->create(['rota_date_id' => $this->date->id, 'rota_role_id' => $this->role->id, 'person_id' => $this->guest->id]);
    $publisher = app(RotaPublisher::class);

    $publisher->requestAvailability($this->rota);
    $publisher->publish($this->rota);
    $publisher->sendAnnouncement($this->rota->fresh(), 'Hello');
    $publisher->unpublish($this->rota->fresh());

    expect(Notification::sentNotifications())->not->toBeEmpty();
    foreach (Notification::sentNotifications() as $notifiableClass => $byId) {
        expect($notifiableClass)->toBe(User::class);
    }
});

it('the route is throttled', function () {
    foreach (range(1, 60) as $i) {
        $this->get(PR_HOST.'/r/nope');
    }

    $this->get(PR_HOST.'/r/nope')->assertStatus(429);
});

it('saves availability for the right person when membership ids differ from person ids', function () {
    $other = PortalSection::factory()->create();
    foreach ([$this->admin->person, $this->holder->person, $this->guest] as $existing) {
        Members::add($other, $existing);
    }
    $guest = prGuest($this->section, 'Late', 'Guest');
    expect(\DB::table('portal_section_person')->where('person_id', $guest->id)->value('id'))->not->toBe($guest->id);

    prPage()->call('pick', $guest->id)->call('cycle', $this->date->id)->assertSet('notice', null);

    expect(Answer::query()->where('person_id', $guest->id)->where('rota_date_id', $this->date->id)->value('status'))->toBe(AvailabilityStatus::Available);
});
