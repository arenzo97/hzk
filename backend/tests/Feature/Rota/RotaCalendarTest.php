<?php

namespace Tests\Feature\Rota\RotaCalendarTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Rotas\RotaCalendar;
use App\Portal\Rotas\RotaCleanup;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Sections\SectionMembers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function d(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'Europe/London');
}

it('toggles a date on and off', function () {
    $rota = Rota::factory()->create();
    $calendar = app(RotaCalendar::class);

    $date = $calendar->toggleDate($rota, d('2026-02-15'));
    expect($date)->toBeInstanceOf(RotaDate::class)
        ->and($rota->dates()->count())->toBe(1)
        ->and($date->date->format('Y-m-d'))->toBe('2026-02-15');

    expect($calendar->toggleDate($rota, d('2026-02-15')))->toBeNull()
        ->and($rota->dates()->count())->toBe(0);
});

it('allows today but refuses a past date', function () {
    $rota = Rota::factory()->create();
    $calendar = app(RotaCalendar::class);

    expect($calendar->toggleDate($rota, d('2026-02-10')))->not->toBeNull();
    expect(fn () => $calendar->toggleDate($rota, d('2026-02-09')))->toThrow(InvalidArgumentException::class);
});

it('clears availability and assignments when a date is removed', function () {
    $rota = Rota::factory()->create();
    $person = Person::factory()->create();
    $date = RotaDate::factory()->for($rota)->create(['date' => '2026-02-15']);
    RotaAvailability::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'status' => AvailabilityStatus::Available]);
    RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'rota_role_id' => null]);

    app(RotaCalendar::class)->toggleDate($rota, d('2026-02-15'));

    expect(RotaAvailability::count())->toBe(0)->and(RotaAssignment::count())->toBe(0);
});

it('adds a weekday pattern across the DST change, skipping existing and past dates', function () {
    $rota = Rota::factory()->create();
    RotaDate::factory()->for($rota)->create(['date' => '2026-03-08']);
    $calendar = app(RotaCalendar::class);

    $added = $calendar->addPattern($rota, 7, d('2026-03-01'), d('2026-04-30'));

    $dates = $rota->dates()->get()->map(fn ($x) => $x->date->format('Y-m-d'))->all();
    expect($added)->toBe(8)
        ->and($dates)->toBe(['2026-03-01', '2026-03-08', '2026-03-15', '2026-03-22', '2026-03-29', '2026-04-05', '2026-04-12', '2026-04-19', '2026-04-26']);

    $past = Rota::factory()->create();
    expect($calendar->addPattern($past, 7, d('2026-02-01'), d('2026-02-15')))->toBe(1)
        ->and($past->dates()->first()->date->format('Y-m-d'))->toBe('2026-02-15');
});

it('throws when a pattern would yield more than 60 dates', function () {
    $rota = Rota::factory()->create();

    expect(fn () => app(RotaCalendar::class)->addPattern($rota, 1, d('2026-02-16'), d('2027-12-31')))
        ->toThrow(InvalidArgumentException::class);
    expect($rota->dates()->count())->toBe(0);
});

it('updates a date label and notes but refuses past dates', function () {
    $rota = Rota::factory()->create();
    $future = RotaDate::factory()->for($rota)->create(['date' => '2026-02-15']);
    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-01']);
    $calendar = app(RotaCalendar::class);

    $calendar->updateDate($future, 'Easter', 'Bring bread');
    expect($future->fresh()->label)->toBe('Easter')->and($future->fresh()->notes)->toBe('Bring bread');

    expect(fn () => $calendar->updateDate($past, 'x', null))->toThrow(InvalidArgumentException::class);
});

it('builds a Monday-first month grid', function () {
    $rota = Rota::factory()->create();
    $date = RotaDate::factory()->for($rota)->create(['date' => '2026-02-10']);

    $weeks = app(RotaCalendar::class)->month($rota, 2026, 2);

    expect($weeks)->toHaveCount(5)
        ->and($weeks[0][0]['date']->format('Y-m-d'))->toBe('2026-01-26')
        ->and($weeks[0][0]['inMonth'])->toBeFalse()
        ->and($weeks[0][6]['date']->format('Y-m-d'))->toBe('2026-02-01')
        ->and($weeks[0][6]['inMonth'])->toBeTrue()
        ->and($weeks[4][6]['date']->format('Y-m-d'))->toBe('2026-03-01');

    $flat = collect($weeks)->flatten(1)->keyBy(fn ($day) => $day['date']->format('Y-m-d'));
    expect($flat['2026-02-10']['isToday'])->toBeTrue()
        ->and($flat['2026-02-10']['isPast'])->toBeFalse()
        ->and($flat['2026-02-10']['rotaDate']->is($date))->toBeTrue()
        ->and($flat['2026-02-09']['isPast'])->toBeTrue()
        ->and($flat['2026-02-09']['isToday'])->toBeFalse()
        ->and($flat['2026-02-11']['rotaDate'])->toBeNull();
});

it('judges today in the portal timezone', function () {
    config(['portal.timezone' => 'Pacific/Auckland']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 23:00', 'UTC'));
    $rota = Rota::factory()->create();

    $flat = collect(app(RotaCalendar::class)->month($rota, 2026, 2))->flatten(1)->keyBy(fn ($day) => $day['date']->format('Y-m-d'));

    expect($flat['2026-02-11']['isToday'])->toBeTrue()->and($flat['2026-02-10']['isPast'])->toBeTrue();
});

it('returns a month with no rota dates', function () {
    $rota = Rota::factory()->create();

    $weeks = app(RotaCalendar::class)->month($rota, 2026, 8);

    expect(collect($weeks)->flatten(1)->pluck('rotaDate')->filter()->count())->toBe(0)
        ->and($weeks)->toHaveCount(6);
});

function memberOf(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

it('removes only future rows when a member leaves, and sends nothing', function () {
    Notification::fake();
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    $other = Rota::factory()->create();
    $user = memberOf($section);
    $actor = memberOf($section, PortalRole::Admin);
    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-01']);
    $today = RotaDate::factory()->for($rota)->create(['date' => '2026-02-10']);
    $future = RotaDate::factory()->for($rota)->create(['date' => '2026-02-20']);
    $elsewhere = RotaDate::factory()->for($other)->create(['date' => '2026-02-20']);
    foreach ([$past, $today, $future, $elsewhere] as $date) {
        RotaAvailability::create(['rota_date_id' => $date->id, 'person_id' => $user->person_id, 'status' => AvailabilityStatus::Available]);
        RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $user->person_id, 'rota_role_id' => null]);
        RotaPublishedAssignment::create([
            'rota_id' => $date->rota_id, 'person_id' => $user->person_id, 'person_name' => $user->person->name, 'rota_date_id' => $date->id,
            'date' => $date->date, 'role_name' => 'Door', 'role_sort' => 1,
        ]);
    }

    app(SectionMembers::class)->remove($section, $user->person, $actor);

    expect(RotaAvailability::pluck('rota_date_id')->all())->toEqualCanonicalizing([$past->id, $elsewhere->id])
        ->and(RotaAssignment::pluck('rota_date_id')->all())->toEqualCanonicalizing([$past->id, $elsewhere->id])
        ->and(RotaPublishedAssignment::pluck('rota_date_id')->all())->toEqualCanonicalizing([$past->id, $elsewhere->id])
        ->and($user->portalSections()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('can be called directly', function () {
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    $person = Person::factory()->create();
    $date = RotaDate::factory()->for($rota)->create(['date' => '2026-02-20']);
    RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'rota_role_id' => null]);

    app(RotaCleanup::class)->memberLeft($section, $person);

    expect(RotaAssignment::count())->toBe(0);
});

it('decides who may manage rotas like members', function () {
    $directory = app(SectionDirectory::class);
    $section = PortalSection::factory()->create();
    $inactive = PortalSection::factory()->inactive()->create();
    $admin = memberOf($section, PortalRole::Admin);
    $inactiveAdmin = memberOf($inactive, PortalRole::Admin);
    $member = memberOf($section);
    $manager = User::factory()->create();
    $manager->assignRole(Role::firstOrCreate(['name' => 'member-manager', 'guard_name' => 'web'])
        ->givePermissionTo(Permission::firstOrCreate(['name' => 'ManageAllMembers:PortalSection', 'guard_name' => 'web'])));

    expect($directory->canManageRotas($admin, $section))->toBeTrue()
        ->and($directory->canManageRotas($manager, $section))->toBeTrue()
        ->and($directory->canManageRotas($manager, $inactive))->toBeTrue()
        ->and($directory->canManageRotas($member, $section))->toBeFalse()
        ->and($directory->canManageRotas($inactiveAdmin, $inactive))->toBeFalse();
});

it('treats a concurrent insert of the same date as already present', function () {
    $rota = Rota::factory()->create();
    $existing = RotaDate::query()->create(['rota_id' => $rota->id, 'date' => '2026-02-20']);

    $result = app(RotaCalendar::class)->addDate($rota, CarbonImmutable::parse('2026-02-20'));

    expect($result->id)->toBe($existing->id)
        ->and($rota->dates()->count())->toBe(1);
});
