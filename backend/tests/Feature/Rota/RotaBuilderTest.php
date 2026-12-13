<?php

namespace Tests\Feature\Rota\RotaBuilderTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\Rotas\RotaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function member(PortalSection $section, string $name, array $tags = []): User
{
    $user = User::factory()->create(['first_name' => $name, 'last_name' => 'Test']);
    $user->portalSections()->attach($section, ['role' => PortalRole::Member->value, 'tags' => $tags]);

    return $user;
}

function fixture(): array
{
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();

    return [$section, $rota, RotaDate::factory()->for($rota)->create(['date' => '2026-02-15'])];
}

it('adds roles with normalised tags, appending sort, and updates and reorders them', function () {
    [, $rota] = fixture();
    $builder = app(RotaBuilder::class);

    $a = $builder->addRole($rota, 'Keys', [' Keys', 'KEYS', 'piano']);
    $b = $builder->addRole($rota, 'Vocals', []);

    expect($a->suggested_tags)->toBe(['keys', 'piano'])
        ->and($b->sort)->toBeGreaterThan($a->sort);

    $builder->updateRole($a, 'Keyboard', ['Synth']);
    expect($a->fresh()->name)->toBe('Keyboard')->and($a->fresh()->suggested_tags)->toBe(['synth']);

    $builder->reorderRoles($rota, [$b->id, $a->id]);
    expect($rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$b->id, $a->id]);
});

it('orders candidates by matches, availability, then name', function () {
    [$section, $rota, $date] = fixture();
    $builder = app(RotaBuilder::class);
    $role = $builder->addRole($rota, 'Band', ['keys', 'vocals']);

    $both = member($section, 'Zed', ['keys', 'vocals']);
    $oneUnavailable = member($section, 'Amy', ['keys']);
    $oneAvailable = member($section, 'Bob', ['vocals']);
    $noneAvailable = member($section, 'Cat', ['drums']);
    $noneUnanswered = member($section, 'Dan', []);

    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $oneUnavailable->id, 'status' => AvailabilityStatus::Unavailable]);
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $oneAvailable->id, 'status' => AvailabilityStatus::Available]);
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $noneAvailable->id, 'status' => AvailabilityStatus::Available]);

    $rows = $builder->candidates($rota, $date, $role);

    expect($rows->pluck('user.id')->all())->toBe([$both->id, $oneAvailable->id, $oneUnavailable->id, $noneAvailable->id, $noneUnanswered->id])
        ->and($rows->pluck('matches')->all())->toBe([2, 1, 1, 0, 0])
        ->and($rows[2]['availability'])->toBe(AvailabilityStatus::Unavailable)
        ->and($rows[4]['availability'])->toBeNull()
        ->and($rows[0]['tags'])->toBe(['keys', 'vocals']);
});

it('has zero matches without a role and sorts by availability then name', function () {
    [$section, $rota, $date] = fixture();
    $b = member($section, 'Bob');
    $a = member($section, 'Amy');
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $b->id, 'status' => AvailabilityStatus::Available]);

    $rows = app(RotaBuilder::class)->candidates($rota, $date, null);

    expect($rows->pluck('user.id')->all())->toBe([$b->id, $a->id])->and($rows->pluck('matches')->all())->toBe([0, 0]);
});

it('excludes non-members, including a manage-all holder who is not a member', function () {
    [$section, $rota, $date] = fixture();
    $in = member($section, 'Amy');
    User::factory()->create();
    $admin = User::factory()->create();
    $admin->portalSections()->attach(PortalSection::factory()->create(), ['role' => PortalRole::Admin->value]);

    expect(app(RotaBuilder::class)->candidates($rota, $date, null)->pluck('user.id')->all())->toBe([$in->id]);
});

it('assigns unavailable members', function () {
    [$section, $rota, $date] = fixture();
    $user = member($section, 'Amy');
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $user->id, 'status' => AvailabilityStatus::Unavailable]);

    $assignment = app(RotaBuilder::class)->assign($date, $user, null);

    expect($assignment->exists)->toBeTrue()->and(RotaAssignment::count())->toBe(1);
});

it('does not create duplicates, including with a null role, and returns the existing row', function () {
    [$section, $rota, $date] = fixture();
    $user = member($section, 'Amy');
    $builder = app(RotaBuilder::class);
    $role = $builder->addRole($rota, 'Keys', []);

    $first = $builder->assign($date, $user, null);
    $again = $builder->assign($date, $user, null);
    $withRole = $builder->assign($date, $user, $role);
    $withRoleAgain = $builder->assign($date, $user, $role);

    expect($again->id)->toBe($first->id)
        ->and($withRoleAgain->id)->toBe($withRole->id)
        ->and(RotaAssignment::count())->toBe(2);
});

it('returns the existing row when the same assignment already exists', function () {
    [$section, , $date] = fixture();
    $user = member($section, 'Amy');
    $existing = RotaAssignment::create(['rota_date_id' => $date->id, 'user_id' => $user->id, 'rota_role_id' => null]);

    expect(app(RotaBuilder::class)->assign($date, $user, null)->id)->toBe($existing->id);
});

it('refuses past dates, non-members and a role from another rota', function () {
    [$section, $rota, $date] = fixture();
    $user = member($section, 'Amy');
    $builder = app(RotaBuilder::class);
    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-09']);
    $otherRole = RotaRole::factory()->for(Rota::factory()->for($section, 'section')->create())->create();

    expect(fn () => $builder->assign($past, $user, null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $builder->assign($date, User::factory()->create(), null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $builder->assign($date, $user, $otherRole))->toThrow(InvalidArgumentException::class)
        ->and(RotaAssignment::count())->toBe(0);
});

it('unassigns, and does nothing when the row is missing', function () {
    [$section, , $date] = fixture();
    $user = member($section, 'Amy');
    $builder = app(RotaBuilder::class);

    $builder->unassign($date, $user, null);
    $builder->assign($date, $user, null);
    $builder->unassign($date, $user, null);

    expect(RotaAssignment::count())->toBe(0);
});

it('removes a role and its assignments, keeping roleless ones', function () {
    [$section, $rota, $date] = fixture();
    $user = member($section, 'Amy');
    $builder = app(RotaBuilder::class);

    $builder->assign($date, $user, null);
    expect($builder->hasRolelessAssignments($rota))->toBeTrue();

    $role = $builder->addRole($rota, 'Keys', []);
    $builder->assign($date, $user, $role);
    expect(RotaAssignment::count())->toBe(2)->and($builder->hasRolelessAssignments($rota))->toBeTrue();

    $builder->removeRole($role);

    expect(RotaRole::count())->toBe(0)->and(RotaAssignment::count())->toBe(1);
});

it('reports no roleless assignments when there are none', function () {
    [, $rota] = fixture();

    expect(app(RotaBuilder::class)->hasRolelessAssignments($rota))->toBeFalse();
});

it('creates a rota with normalised roles in a section', function () {
    $section = PortalSection::factory()->create();

    $rota = app(RotaBuilder::class)->createRota($section, [
        'name' => '  Sunday band ',
        'description' => 'Weekly',
        'roles' => [['name' => 'Keys', 'tags' => ['Piano ', 'piano']], ['name' => 'Vocals', 'tags' => []]],
    ]);

    expect($rota->portal_section_id)->toBe($section->id)
        ->and($rota->name)->toBe('Sunday band')
        ->and($rota->isPublished())->toBeFalse()
        ->and($rota->roles->pluck('name')->all())->toBe(['Keys', 'Vocals'])
        ->and($rota->roles->first()->suggested_tags)->toBe(['piano']);
});

it('creates a rota without roles or description', function () {
    $rota = app(RotaBuilder::class)->createRota(PortalSection::factory()->create(), ['name' => 'Rota']);

    expect($rota->roles)->toHaveCount(0)->and($rota->description)->toBeNull();
});
