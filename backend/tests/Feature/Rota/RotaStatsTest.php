<?php

use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Rotas\RotaStats;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create();
    $this->drums = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums']);
    $this->keys = RotaRole::factory()->for($this->rota)->create(['name' => 'Keys']);
    $this->admin = User::factory()->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
    $this->admin->portalSections()->attach($this->section, ['role' => PortalRole::Admin->value]);
    $this->pat = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Player']);
    $this->olive = User::factory()->create(['first_name' => 'Olive', 'last_name' => 'Other']);
    $this->sam = User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Spare']);
    foreach ([$this->pat, $this->olive, $this->sam] as $u) {
        $u->portalSections()->attach($this->section, ['role' => PortalRole::Member->value]);
    }
    $day = fn (int $n) => PortalTime::today()->addDays($n)->format('Y-m-d');
    $this->d1 = RotaDate::query()->create(['rota_id' => $this->rota->id, 'date' => $day(3), 'label' => 'Easter']);
    $this->d2 = RotaDate::query()->create(['rota_id' => $this->rota->id, 'date' => $day(10)]);
    $this->d3 = RotaDate::query()->create(['rota_id' => $this->rota->id, 'date' => $day(17), 'completed_at' => now()]);
    $this->past = RotaDate::query()->create(['rota_id' => $this->rota->id, 'date' => $day(-5)]);
    $give = fn (RotaDate $d, RotaRole $r, User $u) => RotaAssignment::query()->create(['rota_date_id' => $d->id, 'rota_role_id' => $r->id, 'user_id' => $u->id]);
    $give($this->d1, $this->drums, $this->pat);
    $give($this->d1, $this->keys, $this->pat);
    $give($this->d2, $this->drums, $this->sam);
    $give($this->past, $this->drums, $this->olive);
    RotaAvailability::query()->create(['rota_date_id' => $this->d1->id, 'user_id' => $this->pat->id, 'status' => AvailabilityStatus::Unavailable]);
    RotaAvailability::query()->create(['rota_date_id' => $this->d2->id, 'user_id' => $this->sam->id, 'status' => AvailabilityStatus::Available]);
    RotaAvailability::query()->create(['rota_date_id' => $this->past->id, 'user_id' => $this->olive->id, 'status' => AvailabilityStatus::Available]);
});

it('computes per member counts and double-role dates over future draft assignments', function () {
    $stats = app(RotaStats::class)->for($this->rota);

    $rows = collect($stats['perMember']);
    expect($rows->pluck('user.name')->all())->toEqual(['Pat Player', 'Sam Spare', 'Ann Admin', 'Olive Other']);
    expect($rows->firstWhere('user.name', 'Pat Player')['count'])->toBe(2);
    expect($rows->firstWhere('user.name', 'Pat Player')['doubleRoleDates'])->toHaveCount(1);
    expect($rows->firstWhere('user.name', 'Sam Spare')['doubleRoleDates'])->toBe([]);
    expect($rows->firstWhere('user.name', 'Olive Other')['count'])->toBe(0);
});

it('lists unfilled roles, skipping complete and past dates', function () {
    $stats = app(RotaStats::class)->for($this->rota);

    expect($stats['unfilled'])->toHaveCount(1);
    expect($stats['unfilled'][0]['roles'])->toBe(['Keys']);
    expect($stats['unfilled'][0]['date']->toDateString())->toBe($this->d2->date->toDateString());
});

it('finds members assigned on a date they marked unavailable', function () {
    $stats = app(RotaStats::class)->for($this->rota);

    expect($stats['unavailableAssigned'])->toHaveCount(2);
    expect($stats['unavailableAssigned'][0]['user']->name)->toBe('Pat Player');
    expect(collect($stats['unavailableAssigned'])->pluck('role')->sort()->values()->all())->toBe(['Drums', 'Keys']);
});

it('lists unused members and availability answers', function () {
    $stats = app(RotaStats::class)->for($this->rota);

    expect(collect($stats['unused'])->pluck('name')->sort()->values()->all())->toBe(['Ann Admin', 'Olive Other']);
    expect($stats['availability'])->toBe(['answered' => 2, 'notAnswered' => 2]);
});

it('uses a fixed number of queries', function () {
    DB::enableQueryLog();
    app(RotaStats::class)->for($this->rota);
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(10);
});

it('shows stats to managers only', function () {
    Livewire::actingAs($this->admin)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('tab', 'publish')
        ->assertSee('Unfilled roles')->assertSee('Pat Player');

    app(RotaPublisher::class)->publish($this->rota);
    $component = Livewire::actingAs($this->pat)
        ->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id])
        ->set('tab', 'publish');
    $component->assertDontSee('Unfilled roles')->assertDontSee('Review &amp; publish', false);
});

it('lists roleless rota dates with nobody as unfilled People, unless filled or complete', function () {
    $rota = Rota::factory()->for($this->section, 'section')->create();
    $day = fn (int $n) => PortalTime::today()->addDays($n)->format('Y-m-d');
    $empty = RotaDate::query()->create(['rota_id' => $rota->id, 'date' => $day(4)]);
    $filled = RotaDate::query()->create(['rota_id' => $rota->id, 'date' => $day(5)]);
    RotaDate::query()->create(['rota_id' => $rota->id, 'date' => $day(6), 'completed_at' => now()]);
    RotaAssignment::query()->create(['rota_date_id' => $filled->id, 'rota_role_id' => null, 'user_id' => $this->pat->id]);

    $stats = app(RotaStats::class)->for($rota);

    expect($stats['unfilled'])->toHaveCount(1);
    expect($stats['unfilled'][0]['roles'])->toBe(['People']);
    expect($stats['unfilled'][0]['date']->toDateString())->toBe($empty->date->toDateString());
});
