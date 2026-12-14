<?php

namespace Tests\Feature\Rota\RotaPeopleTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaAnnouncementNotification;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaCleanup;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Sections\SectionMembers;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
    Notification::fake();

    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->date = RotaDate::factory()->for($this->rota)->create(['date' => '2026-02-15']);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Keys', 'sort' => 1]);
});

afterEach(fn () => Carbon::setTestNow());

function noAccount(PortalSection $section, string $first, ?string $email = null): Person
{
    return Members::add($section, Person::factory()->create(['first_name' => $first, 'last_name' => 'Smith', 'email' => $email]));
}

it('an account-less person can be assigned and published', function () {
    $person = noAccount($this->section, 'Cara');

    $assignment = app(RotaBuilder::class)->assign($this->date, $person, $this->role);
    app(RotaPublisher::class)->publish($this->rota);

    expect($assignment->person_id)->toBe($person->id)
        ->and(RotaPublishedAssignment::query()->where('person_id', $person->id)->count())->toBe(1);
});

it('publish emails an account-less person who has an email', function () {
    $person = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertSentTo($person, RotaPublishedNotification::class);
});

it('publish skips an account-less person without an email', function () {
    $person = noAccount($this->section, 'Cara');
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertNotSentTo($person, RotaPublishedNotification::class);
    expect($this->rota->refresh()->isPublished())->toBeTrue();
});

it('sends an account holder their publish email through their user', function () {
    $user = User::factory()->create();
    $person = Members::add($this->section, $user);
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertSentTo($user, RotaPublishedNotification::class);
    Notification::assertNotSentTo($person, RotaPublishedNotification::class);
});

it('the bell announcement only goes to account holders', function () {
    $user = User::factory()->create();
    $holder = Members::add($this->section, $user);
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $holder, $this->role);
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaPublisher::class)->setAnnouncement($this->rota, 'Bring music');

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertSentTo($user, RotaAnnouncementNotification::class);
    Notification::assertNotSentTo($cara, RotaAnnouncementNotification::class);
    Notification::assertSentTo($cara, RotaPublishedNotification::class);
});

it('the share page lists account-less people by name', function () {
    $person = noAccount($this->section, 'Cara');
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);
    app(RotaPublisher::class)->publish($this->rota);
    $share = app(PublicShares::class)->create($this->rota, User::factory()->create());

    $this->get('http://portal.hzk.test/share/'.$share->token)->assertOk()->assertSee('Cara Smith');
});

it('memberLeft clears a person\'s future rows', function () {
    $person = noAccount($this->section, 'Cara');
    $past = RotaDate::factory()->for($this->rota)->create(['date' => '2026-02-01']);
    RotaAssignment::query()->create(['rota_date_id' => $past->id, 'person_id' => $person->id, 'rota_role_id' => $this->role->id]);
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);
    RotaAvailability::query()->create(['rota_date_id' => $this->date->id, 'person_id' => $person->id, 'status' => 'available']);
    app(RotaPublisher::class)->publish($this->rota);

    app(RotaCleanup::class)->memberLeft($this->section, $person);

    expect(RotaAssignment::query()->where('person_id', $person->id)->pluck('rota_date_id')->all())->toBe([$past->id])
        ->and(RotaAvailability::query()->where('person_id', $person->id)->exists())->toBeFalse()
        ->and(RotaPublishedAssignment::query()->where('person_id', $person->id)->pluck('date')->map->format('Y-m-d')->all())->toBe(['2026-02-01']);
});

it('clears an account-less person\'s future rows when they are removed from the section', function () {
    $person = noAccount($this->section, 'Cara');
    Members::add(PortalSection::factory()->create(), $person);
    $admin = User::factory()->create();
    Members::add($this->section, $admin, PortalRole::Admin);
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(SectionMembers::class)->remove($this->section, $person, $admin);

    expect(RotaAssignment::query()->where('person_id', $person->id)->exists())->toBeFalse();
});

it('emails the published announcement to an account-less person only by mail', function () {
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    $dan = noAccount($this->section, 'Dan', 'dan@example.test');
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaBuilder::class)->assign($this->date, $dan, $this->role);
    app(RotaPublisher::class)->publish($this->rota);
    Notification::fake();

    app(RotaPublisher::class)->setAnnouncement($this->rota, 'Bring music');
    app(RotaBuilder::class)->unassign($this->date, $dan, $this->role);
    app(RotaPublisher::class)->publishChanges($this->rota->fresh());

    Notification::assertSentTo($cara, RotaAnnouncementNotification::class, fn ($n) => $n->via($cara) === ['mail']);
    Notification::assertSentTo($dan, RotaChangedNotification::class);
    Notification::assertNotSentTo($dan, RotaAnnouncementNotification::class);
});

it('emails a withdrawn rota to an account-less person with an email', function () {
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaPublisher::class)->publish($this->rota);

    app(RotaPublisher::class)->unpublish($this->rota->fresh());

    Notification::assertSentTo($cara, RotaWithdrawnNotification::class, fn ($n) => str_contains((string) $n->toMail($cara)->render(), 'Hi Cara'));
});

it('asks only account holders for availability for now', function () {
    $user = User::factory()->create();
    Members::add($this->section, $user);
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');

    app(RotaPublisher::class)->requestAvailability($this->rota);

    Notification::assertSentTo($user, RotaAvailabilityRequestNotification::class);
    Notification::assertNotSentTo($cara, RotaAvailabilityRequestNotification::class);
});

it('lets a manager pick and assign an account-less person in the build grid', function () {
    Filament::setCurrentPanel('portal');
    $admin = User::factory()->create();
    Members::add($this->section, $admin, PortalRole::Admin);
    $cara = noAccount($this->section, 'Cara');

    Livewire::actingAs($admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSee('Cara Smith')
        ->call('assign', $this->date->id, $this->role->id, $cara->id)
        ->assertSee('Cara Smith');

    expect(RotaAssignment::query()->where('person_id', $cara->id)->exists())->toBeTrue();
});
