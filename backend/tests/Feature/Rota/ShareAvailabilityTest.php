<?php

namespace Tests\Feature\Rota\ShareAvailabilityTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\Members;

function saUser(PortalSection $section, PortalRole $role = PortalRole::Member, array $attrs = []): User
{
    $user = User::factory()->create($attrs);
    Members::add($section, $user, $role);

    return $user;
}

function saPage(User $user)
{
    return Livewire::actingAs($user)->test(RotaPage::class, ['slug' => test()->section->slug, 'rota' => (string) test()->rota->id])->set('tab', 'availability');
}

/** An action inside the mounted share modal (relative to it). */
function saNested(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent($name === 'sendAvailabilityRequest' ? 'sendRequestActions' : 'publicLinkActions');
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Band rota', 'availability_open' => true]);
    $this->date = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(3)->format('Y-m-d'), 'Easter')->create();
    $this->admin = saUser($this->section, PortalRole::Admin, ['first_name' => 'Ada', 'last_name' => 'Admin']);
    $this->answered = saUser($this->section, PortalRole::Member, ['first_name' => 'Ann', 'last_name' => 'Answered']);
    $this->quiet = saUser($this->section, PortalRole::Member, ['first_name' => 'Quinn', 'last_name' => 'Quiet']);
    $this->guest = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina', 'last_name' => 'Guest', 'email' => 'gina@example.test']));
    app(RotaAvailability::class)->set($this->date, $this->answered->person, AvailabilityStatus::Available);
});

it('requestAvailability can resend to account holders who have not answered and reports the count', function () {
    $publisher = app(RotaPublisher::class);
    $nomail = saUser($this->section, PortalRole::Member, ['first_name' => 'No', 'last_name' => 'Mail']);
    $nomail->forceFill(['email' => ''])->save();
    $this->rota->update(['availability_requested_at' => now()]);

    expect($publisher->availabilityRequestRecipients($this->rota, onlyUnanswered: true)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->admin->id, $this->quiet->id, $nomail->id])->sort()->values()->all());

    expect($publisher->requestAvailability($this->rota, onlyUnanswered: true, again: true))->toBe(3);
    Notification::assertSentTo($this->quiet, RotaAvailabilityRequestNotification::class, fn ($n) => $n->via($this->quiet) === ['mail', 'database']);
    Notification::assertSentTo($nomail, RotaAvailabilityRequestNotification::class, fn ($n) => $n->via($nomail) === ['database']);
    Notification::assertNotSentTo($this->answered, RotaAvailabilityRequestNotification::class);

    expect($publisher->requestAvailability($this->rota, onlyUnanswered: false, again: true))->toBe(4);
    Notification::assertSentToTimes($this->answered, RotaAvailabilityRequestNotification::class, 1);

    foreach (Notification::sentNotifications() as $notifiableClass => $byId) {
        expect($notifiableClass)->toBe(User::class);
    }
});

it('a resend sends nothing while the rota is not collecting', function () {
    $this->rota->update(['availability_open' => false]);

    expect(app(RotaPublisher::class)->requestAvailability($this->rota, again: true))->toBe(0)
        ->and($this->rota->fresh()->availability_open)->toBeFalse();
    Notification::assertNothingSent();
});

it('the bell entry links to the rota', function () {
    $data = (new RotaAvailabilityRequestNotification($this->rota))->toDatabase($this->quiet);

    expect($data['title'])->toContain('Band rota');
});

it('shows the Share availability link button to managers only, on the Availability step', function () {
    saPage($this->admin)->assertActionVisible('shareAvailability')->assertSee('Share availability link')
        ->assertDontSee('Share with people without an account');
    saPage($this->admin)->set('tab', 'calendar')->assertActionHidden('shareAvailability');
    saPage($this->quiet)->assertActionHidden('shareAvailability')->assertDontSee('Share availability link');
});

it('opens a modal with the two tabs and the live recipient count', function () {
    saPage($this->admin)->mountAction('shareAvailability')
        ->assertMountedActionModalSee(['Share to users', 'Share public link', 'Only people who haven\'t answered yet', 'Send to 2 people'])
        ->assertMountedActionModalSeeHtml(['role="status"', 'aria-label="Share availability"', 'Share availability'])
        ->assertSchemaStateSet(['onlyUnanswered' => true])
        ->fillForm(['onlyUnanswered' => false])
        ->assertMountedActionModalSee('Send to 3 people');
});

it('sends the request to account holders who have not answered, never the account-less', function () {
    saPage($this->admin)->mountAction('shareAvailability')->callAction(saNested('sendAvailabilityRequest'))
        ->assertNotified('Availability request sent to 2 people');

    Notification::assertSentTo($this->quiet, RotaAvailabilityRequestNotification::class);
    Notification::assertSentTo($this->admin, RotaAvailabilityRequestNotification::class);
    Notification::assertNotSentTo($this->answered, RotaAvailabilityRequestNotification::class);
    foreach (Notification::sentNotifications() as $notifiableClass => $byId) {
        expect($notifiableClass)->toBe(User::class);
    }
});

it('sends to everyone with an account when the toggle is off', function () {
    saPage($this->admin)->mountAction('shareAvailability')->fillForm(['onlyUnanswered' => false])
        ->callAction(saNested('sendAvailabilityRequest'))
        ->assertNotified('Availability request sent to 3 people');

    Notification::assertSentTo($this->answered, RotaAvailabilityRequestNotification::class);
});

it('disables sending when nobody is left to ask', function () {
    app(RotaAvailability::class)->set($this->date, $this->quiet->person, AvailabilityStatus::Available);
    app(RotaAvailability::class)->set($this->date, $this->admin->person, AvailabilityStatus::Available);

    saPage($this->admin)->mountAction('shareAvailability')
        ->assertMountedActionModalSee('Everyone with an account has answered')
        ->assertActionDisabled(saNested('sendAvailabilityRequest'));
});

it('offers nothing to send while collection is closed and refuses a send', function () {
    $this->rota->update(['availability_open' => false]);

    $page = saPage($this->admin)->mountAction('shareAvailability')
        ->assertMountedActionModalSee('not collecting availability');
    try {
        $page->callAction(saNested('sendAvailabilityRequest'));
    } catch (\Throwable) {
    }
    Notification::assertNothingSent();
});

it('refuses non-managers', function () {
    $page = saPage($this->quiet);
    try {
        $page->mountAction('shareAvailability')->callAction(saNested('sendAvailabilityRequest'));
    } catch (\Throwable) {
    }
    try {
        $page->callAction(saNested('turnOnPublicLink'));
    } catch (\Throwable) {
    }
    Notification::assertNothingSent();
    expect(app(PublicShares::class)->activeFor($this->rota, 'public_rota'))->toBeNull();
});

it('the Share public link tab turns the link on and off and offers a copy button', function () {
    saPage($this->admin)->mountAction('shareAvailability')
        ->assertMountedActionModalSee(['Turn on the public link.', 'Anyone with the link can answer for anyone on the list'])
        ->assertActionVisible(saNested('turnOnPublicLink'))->assertActionDoesNotExist(saNested('turnOffPublicLink'))
        ->callAction(saNested('turnOnPublicLink'));

    $share = app(PublicShares::class)->activeFor($this->rota, 'public_rota');
    expect($share)->not->toBeNull()->and(app(PublicShares::class)->activeFor($this->rota))->toBeNull();

    saPage($this->admin)->mountAction('shareAvailability')
        ->assertMountedActionModalSeeHtml(['/r/'.$share->token, 'Copy link', 'aria-label="Public link"', 'Link copied'])
        ->assertActionDoesNotExist(saNested('turnOnPublicLink'))->assertActionVisible(saNested('turnOffPublicLink'))
        ->callAction(saNested('turnOffPublicLink'));

    expect(app(PublicShares::class)->activeFor($this->rota, 'public_rota'))->toBeNull();
});
