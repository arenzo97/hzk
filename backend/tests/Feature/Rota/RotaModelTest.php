<?php

namespace Tests\Feature\Rota\RotaModelTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Enums\RotaStatus;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Tests\Support\Members;

it('resolves the relations', function () {
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    RotaRole::factory()->for($rota)->create(['name' => 'B', 'sort' => 2]);
    RotaRole::factory()->for($rota)->create(['name' => 'A', 'sort' => 1]);
    $late = RotaDate::factory()->for($rota)->on('2026-02-08')->create();
    $early = RotaDate::factory()->for($rota)->on('2026-02-01')->create();
    $person = Person::factory()->create();
    RotaAvailability::create(['rota_date_id' => $early->id, 'person_id' => $person->id, 'status' => AvailabilityStatus::Available]);
    RotaAssignment::create(['rota_date_id' => $early->id, 'person_id' => $person->id, 'rota_role_id' => null]);
    $old = PublicShare::create(['shareable_type' => $rota->getMorphClass(), 'shareable_id' => $rota->id, 'token' => str_repeat('a', 64), 'revoked_at' => now()]);
    $live = PublicShare::create(['shareable_type' => $rota->getMorphClass(), 'shareable_id' => $rota->id, 'token' => str_repeat('b', 64)]);

    expect($section->rotas)->toHaveCount(1)
        ->and($rota->section->is($section))->toBeTrue()
        ->and($rota->roles->pluck('name')->all())->toBe(['A', 'B'])
        ->and($rota->dates->pluck('id')->all())->toBe([$early->id, $late->id])
        ->and($rota->assignments)->toHaveCount(1)
        ->and($rota->publishedAssignments)->toHaveCount(0)
        ->and($rota->share->is($live))->toBeTrue()
        ->and($early->availabilities)->toHaveCount(1)
        ->and($early->assignments)->toHaveCount(1)
        ->and($early->assignments->first()->person->is($person))->toBeTrue()
        ->and($early->availabilities->first()->person->is($person))->toBeTrue()
        ->and($early->availabilities->first()->status)->toBe(AvailabilityStatus::Available)
        ->and($rota->status)->toBe(RotaStatus::Draft)
        ->and($rota->isPublished())->toBeFalse()
        ->and($rota->availability_open)->toBeFalse()
        ->and($old->revoked_at)->not->toBeNull();

    $rota->update(['status' => RotaStatus::Published]);
    expect($rota->fresh()->isPublished())->toBeTrue();
});

it('casts suggested tags to an array', function () {
    $role = RotaRole::factory()->create(['suggested_tags' => ['band', 'vocals']]);

    expect($role->fresh()->suggested_tags)->toBe(['band', 'vocals'])
        ->and(RotaRole::factory()->create()->fresh()->suggested_tags)->toBe([]);
});

it('cascades deletes from section to rota to its children', function () {
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    $role = RotaRole::factory()->for($rota)->create();
    $date = RotaDate::factory()->for($rota)->create();
    $person = Person::factory()->create();
    RotaAvailability::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'status' => AvailabilityStatus::Unavailable]);
    RotaAssignment::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'rota_role_id' => $role->id]);

    $section->delete();

    expect(Rota::count())->toBe(0)
        ->and(RotaRole::count())->toBe(0)
        ->and(RotaDate::count())->toBe(0)
        ->and(RotaAvailability::count())->toBe(0)
        ->and(RotaAssignment::count())->toBe(0);
});

it('enforces one rota date per rota and entry', function () {
    $rota = Rota::factory()->create();
    $first = RotaDate::factory()->for($rota)->on('2026-03-01')->create();

    RotaDate::factory()->for($rota)->create(['calendar_entry_id' => $first->calendar_entry_id]);
})->throws(UniqueConstraintViolationException::class);

it('enforces one availability answer per date and person', function () {
    $date = RotaDate::factory()->create();
    $person = Person::factory()->create();
    RotaAvailability::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'status' => AvailabilityStatus::Available]);

    RotaAvailability::create(['rota_date_id' => $date->id, 'person_id' => $person->id, 'status' => AvailabilityStatus::Unavailable]);
})->throws(UniqueConstraintViolationException::class);

it('round-trips membership tags as an array', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();
    Members::add($section, $user, PortalRole::Member, ['band', 'tech']);

    expect($section->members()->first()->pivot->tags)->toBe(['band', 'tech']);

    $other = User::factory()->create();
    Members::add($section, $other);

    expect($section->members()->whereKey($other->person_id)->first()->pivot->tags)->toBe([]);
});

it('computes today in the portal timezone', function () {
    Carbon::setTestNow('2026-01-01 23:30:00 UTC');
    config(['portal.timezone' => 'Pacific/Auckland']);

    expect(PortalTime::today()->toDateString())->toBe('2026-01-02');

    config(['portal.timezone' => '']);

    expect(PortalTime::today()->toDateString())->toBe('2026-01-01');

    Carbon::setTestNow();
});
