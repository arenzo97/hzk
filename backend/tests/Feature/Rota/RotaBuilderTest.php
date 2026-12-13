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
use Illuminate\Support\Facades\DB;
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

it('splits candidates into suggested and everyone else, each alphabetical', function () {
    [$section, $rota, $date] = fixture();
    $builder = app(RotaBuilder::class);
    $role = $builder->addRole($rota, 'Band', ['keys', 'vocals']);

    $zedBoth = member($section, 'Zed', ['keys', 'vocals']);
    $amyKeys = member($section, 'Amy', ['keys']);
    $bobVocals = member($section, 'Bob', ['vocals']);
    $catDrums = member($section, 'Cat', ['drums']);
    $anaNone = member($section, 'Ana', []);

    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $amyKeys->id, 'status' => AvailabilityStatus::Unavailable]);
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $catDrums->id, 'status' => AvailabilityStatus::Available]);

    $groups = $builder->candidateGroups($rota, $date, $role);

    expect($groups['suggested']->pluck('user.id')->all())->toBe([$amyKeys->id, $bobVocals->id, $zedBoth->id])
        ->and($groups['others']->pluck('user.id')->all())->toBe([$anaNone->id, $catDrums->id])
        ->and($groups['suggested'][0]['availability'])->toBe(AvailabilityStatus::Unavailable)
        ->and($groups['suggested'][1]['availability'])->toBeNull()
        ->and($groups['suggested'][2]['tags'])->toBe(['keys', 'vocals']);
});

it('returns one alphabetical list without a role or without suggested tags', function () {
    [$section, $rota, $date] = fixture();
    $b = member($section, 'Bob');
    $a = member($section, 'Amy');
    RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $b->id, 'status' => AvailabilityStatus::Available]);
    $untagged = app(RotaBuilder::class)->addRole($rota, 'Plain', []);

    foreach ([null, $untagged] as $role) {
        $groups = app(RotaBuilder::class)->candidateGroups($rota, $date, $role);

        expect($groups['suggested'])->toBeEmpty()->and($groups['others']->pluck('user.id')->all())->toBe([$a->id, $b->id]);
    }
});

it('excludes non-members, including a manage-all holder who is not a member', function () {
    [$section, $rota, $date] = fixture();
    $in = member($section, 'Amy');
    User::factory()->create();
    $admin = User::factory()->create();
    $admin->portalSections()->attach(PortalSection::factory()->create(), ['role' => PortalRole::Admin->value]);

    expect(app(RotaBuilder::class)->candidateGroups($rota, $date, null)['others']->pluck('user.id')->all())->toBe([$in->id]);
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

it('derives date status: empty, partial, complete by roles, with a completed override', function () {
    [$section, $rota, $date] = fixture();
    $keys = RotaRole::factory()->for($rota)->create(['sort' => 1]);
    $vox = RotaRole::factory()->for($rota)->create(['sort' => 2]);
    $builder = app(RotaBuilder::class);
    $a = member($section, 'Amy');

    expect($builder->dateStatus($rota))->toBe([$date->id => 'empty']);

    $builder->assign($date, $a, $keys);
    expect($builder->dateStatus($rota))->toBe([$date->id => 'partial']);

    $builder->assign($date, $a, $vox);
    expect($builder->dateStatus($rota))->toBe([$date->id => 'complete']);

    $other = RotaDate::factory()->for($rota)->create(['date' => '2026-02-22']);
    $builder->setComplete($other, true);
    expect($builder->dateStatus($rota)[$other->id])->toBe('complete');

    $builder->setComplete($other, false);
    expect($builder->dateStatus($rota)[$other->id])->toBe('empty');
});

it('treats any assignment as complete when the rota has no roles', function () {
    [$section, $rota, $date] = fixture();
    $builder = app(RotaBuilder::class);

    expect($builder->dateStatus($rota)[$date->id])->toBe('empty');

    $builder->assign($date, member($section, 'Amy'), null);
    expect($builder->dateStatus($rota)[$date->id])->toBe('complete');
});

it('counts a roleless assignment as partial when the rota has roles', function () {
    [$section, $rota, $date] = fixture();
    RotaRole::factory()->for($rota)->create();
    $builder = app(RotaBuilder::class);
    $builder->assign($date, member($section, 'Amy'), null);

    expect($builder->dateStatus($rota)[$date->id])->toBe('partial');
});

it('computes date status without per-date queries', function () {
    [$section, $rota] = fixture();
    RotaRole::factory()->for($rota)->create();
    foreach (['2026-02-16', '2026-02-17', '2026-02-18', '2026-02-19'] as $d) {
        RotaDate::factory()->for($rota)->create(['date' => $d]);
    }

    DB::enableQueryLog();
    app(RotaBuilder::class)->dateStatus($rota);

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
});

it('refuses to mark a past date complete', function () {
    [, $rota] = fixture();
    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-09']);

    expect(fn () => app(RotaBuilder::class)->setComplete($past, true))->toThrow(InvalidArgumentException::class);
    expect($past->fresh()->completed_at)->toBeNull();
});

it('copies role names, tags and order only from a rota in the same section', function () {
    [$section, $source, $date] = fixture();
    $builder = app(RotaBuilder::class);
    $builder->addRole($source, 'Keys', ['Piano']);
    $keys = $source->roles()->first();
    $builder->addRole($source, 'Drums', []);
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'rota_role_id' => $keys->id, 'user_id' => User::factory()->create()->id]);

    $copy = $builder->createRota($section, ['name' => 'New', 'copy_roles_from' => $source->id]);

    expect($copy->roles->pluck('name')->all())->toBe(['Keys', 'Drums'])
        ->and($copy->roles->first()->suggested_tags)->toBe(['piano'])
        ->and($copy->dates()->count())->toBe(0)
        ->and($copy->assignments()->count())->toBe(0)
        ->and($copy->roles->first()->id)->not->toBe($keys->id);
});

it('appends typed roles after copied ones, skipping duplicate names', function () {
    [$section, $source] = fixture();
    $builder = app(RotaBuilder::class);
    $builder->addRole($source, 'Keys', []);

    $copy = $builder->createRota($section, [
        'name' => 'New',
        'copy_roles_from' => $source->id,
        'roles' => [['name' => 'keys'], ['name' => 'Sound']],
    ]);

    expect($copy->roles->pluck('name')->all())->toBe(['Keys', 'Sound']);
});

it('refuses to copy roles from a rota in another section and creates nothing', function () {
    [$section] = fixture();
    $other = Rota::factory()->create();

    expect(fn () => app(RotaBuilder::class)->createRota($section, ['name' => 'New', 'copy_roles_from' => $other->id]))
        ->toThrow(InvalidArgumentException::class);
    expect(Rota::query()->where('name', 'New')->exists())->toBeFalse();
});
