<?php

namespace Tests\Feature\Rota\RotaPeopleTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\RotaBuildGrid;
use App\Livewire\Portal\RotaMonthGrid;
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
use App\Notifications\RotaPublishedNotification;
use App\Portal\Rotas\PublishedRotaTable;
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
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
    Notification::fake();

    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->date = RotaDate::factory()->for($this->rota)->on('2026-02-15')->create();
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

it('publish does not notify an account-less person even with an email', function () {
    $person = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertNothingSent();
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

it('account holders still get mail and bell as before', function () {
    $user = User::factory()->create();
    $holder = Members::add($this->section, $user);
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $holder, $this->role);
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);

    app(RotaPublisher::class)->publish($this->rota);
    app(RotaPublisher::class)->sendAnnouncement($this->rota->fresh(), 'Bring music');

    Notification::assertSentTo($user, RotaPublishedNotification::class, fn ($n) => $n->via($user) === ['mail']);
    Notification::assertSentTo($user, RotaAnnouncementNotification::class, fn ($n) => in_array('database', $n->via($user), true));
    Notification::assertSentToTimes($user, RotaAnnouncementNotification::class, 1);
    Notification::assertNotSentTo($cara, RotaPublishedNotification::class);
    Notification::assertNotSentTo($cara, RotaAnnouncementNotification::class);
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
    $past = RotaDate::factory()->for($this->rota)->on('2026-02-01')->create();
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

it('publishChanges and announcements do not notify account-less people', function () {
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    $dan = noAccount($this->section, 'Dan', 'dan@example.test');
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaBuilder::class)->assign($this->date, $dan, $this->role);
    app(RotaPublisher::class)->publish($this->rota);
    Notification::fake();

    $sent = app(RotaPublisher::class)->sendAnnouncement($this->rota->fresh(), 'Bring music');
    app(RotaBuilder::class)->unassign($this->date, $dan, $this->role);
    $changes = app(RotaPublisher::class)->publishChanges($this->rota->fresh());

    expect($changes->removed)->toHaveCount(1)->and($sent)->toBe(0);
    Notification::assertNothingSent();
});

it('withdrawn does not notify account-less people', function () {
    $cara = noAccount($this->section, 'Cara', 'cara@example.test');
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaPublisher::class)->publish($this->rota);

    app(RotaPublisher::class)->unpublish($this->rota->fresh());

    Notification::assertNothingSent();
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

it('keeps a pruned person\'s past published row with their name', function () {
    $cara = noAccount($this->section, 'Cara');
    $admin = User::factory()->create();
    Members::add($this->section, $admin, PortalRole::Admin);
    $past = RotaDate::factory()->for($this->rota)->on('2026-02-01')->create();
    RotaAssignment::query()->create(['rota_date_id' => $past->id, 'person_id' => $cara->id, 'rota_role_id' => $this->role->id]);
    app(RotaPublisher::class)->publish($this->rota);

    app(SectionMembers::class)->remove($this->section, $cara, $admin);

    expect(Person::query()->whereKey($cara->id)->exists())->toBeFalse();
    $row = PublishedRotaTable::for($this->rota->fresh())->past()->first();
    expect($row['cells']['Keys'][0]['name'])->toBe('Cara Smith')
        ->and($row['cells']['Keys'][0]['person_id'])->toBeNull()
        ->and(app(RotaPublisher::class)->pendingChanges($this->rota->fresh())->removed)->toBe([]);
});

it('shows a person\'s current name on published rows', function () {
    $cara = noAccount($this->section, 'Cara');
    app(RotaBuilder::class)->assign($this->date, $cara, $this->role);
    app(RotaPublisher::class)->publish($this->rota);

    $cara->update(['first_name' => 'Carol']);

    expect(PublishedRotaTable::for($this->rota->fresh())->upcoming()->first()['cells']['Keys'][0]['name'])->toBe('Carol Smith');
});

it('does not fall back to the person\'s email when the account has none', function () {
    $user = User::factory()->create();
    $person = Members::add($this->section, $user);
    $user->forceFill(['email' => ''])->save();
    $person->update(['email' => 'kept@example.test']);
    app(RotaBuilder::class)->assign($this->date, $person, $this->role);

    app(RotaPublisher::class)->publish($this->rota);

    Notification::assertNothingSent();
});

it('does not create a person when a non-member answers in the availability grid', function () {
    Filament::setCurrentPanel('portal');
    $this->rota->update(['availability_open' => true]);
    Permission::findOrCreate('ViewAll:PortalSection', 'web');
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('ViewAll:PortalSection');
    $people = Person::query()->count();

    Livewire::actingAs($viewer)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])
        ->call('answer', $this->date->id);

    expect(Person::query()->count())->toBe($people)->and($viewer->fresh()->person_id)->toBeNull();
});
