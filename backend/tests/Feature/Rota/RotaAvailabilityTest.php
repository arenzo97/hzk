<?php

namespace Tests\Feature\Rota\RotaAvailabilityTest;

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Rotas\RotaAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function setup3(bool $open = true): array
{
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create(['availability_open' => $open]);
    $user = User::factory()->create();
    $user->portalSections()->attach($section, ['role' => PortalRole::Member->value]);

    return [$section, $rota, $user, RotaDate::factory()->for($rota)->create(['date' => '2026-02-15'])];
}

it('cycles none, available, unavailable, none', function () {
    [, , $user, $date] = setup3();
    $service = app(RotaAvailability::class);

    expect($service->cycle($date, $user))->toBe(AvailabilityStatus::Available)
        ->and($service->cycle($date, $user))->toBe(AvailabilityStatus::Unavailable)
        ->and($service->cycle($date, $user))->toBeNull()
        ->and(\App\Models\RotaAvailability::count())->toBe(0);
});

it('sets and clears an answer', function () {
    [, $rota, $user, $date] = setup3();
    $service = app(RotaAvailability::class);

    $service->set($date, $user, AvailabilityStatus::Unavailable);
    $service->set($date, $user, AvailabilityStatus::Available);
    expect($service->forMember($rota, $user))->toBe([$date->id => AvailabilityStatus::Available]);

    $service->set($date, $user, null);
    expect($service->forMember($rota, $user))->toBe([]);
});

it('refuses non-members, a closed collection and past dates', function () {
    [, $rota, $user, $date] = setup3();
    $service = app(RotaAvailability::class);

    expect(fn () => $service->set($date, User::factory()->create(), AvailabilityStatus::Available))->toThrow(InvalidArgumentException::class);

    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-09']);
    expect(fn () => $service->set($past, $user, AvailabilityStatus::Available))->toThrow(InvalidArgumentException::class);

    $rota->update(['availability_open' => false]);
    expect(fn () => $service->set($date->fresh(), $user, AvailabilityStatus::Available))->toThrow(InvalidArgumentException::class);
});

it('summarises answers and counts only section members as unanswered', function () {
    [$section, $rota, $user, $date] = setup3();
    $second = User::factory()->create();
    $third = User::factory()->create();
    foreach ([$second, $third] as $m) {
        $m->portalSections()->attach($section, ['role' => PortalRole::Member->value]);
    }
    $empty = RotaDate::factory()->for($rota)->create(['date' => '2026-02-22']);
    $service = app(RotaAvailability::class);
    $service->set($date, $user, AvailabilityStatus::Available);
    $service->set($date, $second, AvailabilityStatus::Unavailable);
    $outsider = User::factory()->create();
    \App\Models\RotaAvailability::create(['rota_date_id' => $date->id, 'user_id' => $outsider->id, 'status' => AvailabilityStatus::Available]);

    expect($service->summary($rota))->toBe([
        $date->id => ['available' => 1, 'unavailable' => 1, 'unanswered' => 1],
        $empty->id => ['available' => 0, 'unavailable' => 0, 'unanswered' => 3],
    ]);
});
