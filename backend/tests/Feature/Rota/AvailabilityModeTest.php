<?php

namespace Tests\Feature\Rota\AvailabilityModeTest;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Filament\Portal\Pages\SectionRotasPage;
use App\Livewire\Portal\PublicRota;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaStats;
use App\Portal\Shares\PublicShares;
use Filament\Facades\Filament;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['availability_open' => true, 'availability_mode' => AvailabilityMode::UnavailableOnly]);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums', 'suggested_tags' => ['drums']]);
    $this->admin = User::factory()->create();
    Members::add($this->section, $this->admin, PortalRole::Admin);
    $this->ann = Members::add($this->section, Person::factory()->create(['first_name' => 'Ann', 'last_name' => 'A']), PortalRole::Member, ['drums']);
    $this->bob = Members::add($this->section, Person::factory()->create(['first_name' => 'Bob', 'last_name' => 'B']), PortalRole::Member, ['drums']);
    $this->date = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(3)->format('Y-m-d'))->create();
});

it('defaults to available_unavailable', function () {
    expect(Rota::factory()->for($this->section, 'section')->create()->fresh()->availability_mode)->toBe(AvailabilityMode::AvailableUnavailable);
});

it('unavailable-only offers Not set and Unavailable only', function () {
    $service = app(RotaAvailability::class);

    expect($service->cycle($this->date, $this->ann))->toBe(AvailabilityStatus::Unavailable)
        ->and($service->cycle($this->date, $this->ann))->toBeNull()
        ->and(Answer::query()->count())->toBe(0);

    expect(fn () => $service->set($this->date, $this->ann, AvailabilityStatus::Available))->toThrow(InvalidArgumentException::class);
    expect(Answer::query()->count())->toBe(0);
});

it('Not set stays Not set in the picker, and the person is still suggested', function () {
    app(RotaAvailability::class)->set($this->date, $this->bob, AvailabilityStatus::Unavailable);

    $groups = app(RotaBuilder::class)->candidateGroups($this->rota, $this->date, $this->role);
    $rows = $groups['suggested']->keyBy(fn ($r) => $r['person']->id);

    expect($rows[$this->ann->id]['availability'])->toBeNull()
        ->and($rows[$this->bob->id]['availability'])->toBe(AvailabilityStatus::Unavailable);

    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->html();
    $ann = substr($html, strpos($html, 'pick-'.$this->ann->id), 2000);

    expect($html)->toContain('Suggested for Drums')
        ->and($ann)->toContain('Not set')
        ->and($ann)->not->toContain('No answer')
        ->and(substr($ann, 0, strpos($ann, '</li>')))->not->toMatch('/>\s*Available\s*</');
});

it('the picker says No answer in available/unavailable mode', function () {
    $this->rota->update(['availability_mode' => AvailabilityMode::AvailableUnavailable]);

    $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->html();

    expect($html)->toContain('No answer')->not->toContain('Not set');
});

it('stats report unavailable counts in unavailable-only', function () {
    app(RotaAvailability::class)->set($this->date, $this->bob, AvailabilityStatus::Unavailable);

    $stats = app(RotaStats::class)->for($this->rota);

    expect($stats['mode'])->toBe(AvailabilityMode::UnavailableOnly)
        ->and($stats['unavailableByDate'][$this->date->id])->toBe(1)
        ->and($stats['unavailableByPerson'][$this->bob->id])->toBe(1)
        ->and($stats['unavailableByPerson'][$this->ann->id])->toBe(0);

    $this->rota->update(['availability_mode' => AvailabilityMode::AvailableUnavailable]);
    expect(app(RotaStats::class)->for($this->rota->fresh())['mode'])->toBe(AvailabilityMode::AvailableUnavailable);
});

it('switching mode keeps rows; Available reads as Not set and returns when switched back', function () {
    $this->rota->update(['availability_mode' => AvailabilityMode::AvailableUnavailable]);
    $service = app(RotaAvailability::class);
    $service->set($this->date, $this->ann, AvailabilityStatus::Available);

    $this->rota->update(['availability_mode' => AvailabilityMode::UnavailableOnly]);
    $rota = $this->rota->fresh();

    expect(Answer::query()->count())->toBe(1)
        ->and($service->effective($rota, AvailabilityStatus::Available))->toBeNull()
        ->and($service->effective($rota, AvailabilityStatus::Unavailable))->toBe(AvailabilityStatus::Unavailable)
        ->and($service->forMember($rota, $this->ann))->toBe([])
        ->and($service->cycle($this->date->fresh(), $this->ann))->toBe(AvailabilityStatus::Unavailable);

    $service->set($this->date, $this->ann, null);
    $service->set($this->date, $this->bob, AvailabilityStatus::Unavailable);
    $this->rota->update(['availability_mode' => AvailabilityMode::AvailableUnavailable]);
    expect($service->forMember($this->rota->fresh(), $this->bob))->toHaveCount(1);
});

it('the public rota respects the mode', function () {
    $guest = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina', 'last_name' => 'Guest']));
    $token = app(PublicShares::class)->create($this->rota, $this->admin, 'public_rota')->token;
    Answer::query()->create(['rota_date_id' => $this->date->id, 'person_id' => $guest->id, 'status' => AvailabilityStatus::Available]);

    $page = Livewire::test(PublicRota::class, ['token' => $token])->call('pick', $guest->id)
        ->set('year', $this->date->date->year)->set('month', $this->date->date->month)
        ->assertSee('Each tap toggles unavailable. Not set means you are available.')
        ->assertDontSeeHtml('portal-month__badge');

    $page->call('cycle', $this->date->id);
    expect(Answer::query()->sole()->status)->toBe(AvailabilityStatus::Unavailable)->and(Answer::query()->sole()->source)->toBe('public_link');
    $page->assertSeeHtml('portal-month__badge is-no');

    $page->call('cycle', $this->date->id);
    expect(Answer::query()->count())->toBe(0);

    $page->call('cycle', $this->date->id);
    expect(Answer::query()->sole()->status)->toBe(AvailabilityStatus::Unavailable);

    $this->rota->update(['availability_mode' => AvailabilityMode::AvailableUnavailable]);
    Livewire::test(PublicRota::class, ['token' => $token])->call('pick', $guest->id)
        ->set('year', $this->date->date->year)->set('month', $this->date->date->month)
        ->assertSee('Each tap cycles: available, unavailable, no answer.');
});

it('sets the mode on create and in Settings', function () {
    $create = Livewire::actingAs($this->admin)->test(SectionRotasPage::class, ['slug' => $this->section->slug])
        ->callAction('newRota', ['name' => 'Choir', 'availability_mode' => 'unavailable_only'])
        ->assertHasNoActionErrors();
    $choir = Rota::query()->where('name', 'Choir')->firstOrFail();
    expect($choir->availability_mode)->toBe(AvailabilityMode::UnavailableOnly);

    Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $choir->id])
        ->callAction('settings', ['availability_mode' => 'available_unavailable'])
        ->assertHasNoActionErrors();
    expect($choir->fresh()->availability_mode)->toBe(AvailabilityMode::AvailableUnavailable);
});

it('does not let a non-manager run the rota Settings action', function () {
    $member = User::factory()->create();
    Members::add($this->section, $member);

    Livewire::actingAs($member)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $this->rota->id])
        ->assertActionHidden('settings');
    expect($this->rota->fresh()->availability_mode)->toBe(AvailabilityMode::UnavailableOnly);
});

it('lets a manager rename a rota from Settings without notifying anyone', function () {
    \Illuminate\Support\Facades\Notification::fake();
    \Illuminate\Support\Facades\Mail::fake();

    $page = Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $this->rota->id])
        ->callAction('settings', ['name' => '  Sunday band ', 'description' => 'Weekly', 'availability_mode' => 'available_unavailable'])
        ->assertHasNoActionErrors();

    $fresh = $this->rota->fresh();
    expect($fresh->name)->toBe('Sunday band')->and($fresh->description)->toBe('Weekly')
        ->and($fresh->availability_mode)->toBe(AvailabilityMode::AvailableUnavailable);
    $page->assertSee('Sunday band');
    expect($page->instance()->getTitle())->toBe('Sunday band')
        ->and(array_values($page->instance()->getBreadcrumbs()))->toContain('Sunday band');
    \Illuminate\Support\Facades\Notification::assertNothingSent();
    \Illuminate\Support\Facades\Mail::assertNothingSent();
});

it('prefills Settings with the rota name and description', function () {
    $this->rota->update(['description' => 'Weekly']);

    Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $this->rota->id])
        ->mountAction('settings')
        ->assertSchemaStateSet(['name' => $this->rota->name, 'description' => 'Weekly']);
});

it('refuses a blank or over-long rota name', function () {
    $name = $this->rota->name;
    $page = fn () => Livewire::actingAs($this->admin)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $this->rota->id]);

    $page()->callAction('settings', ['name' => '', 'availability_mode' => 'unavailable_only'])->assertHasActionErrors(['name' => 'required']);
    $page()->callAction('settings', ['name' => str_repeat('a', 121), 'availability_mode' => 'unavailable_only'])->assertHasActionErrors(['name' => 'max']);
    $page()->callAction('settings', ['name' => 'Ok', 'description' => str_repeat('a', 1001), 'availability_mode' => 'unavailable_only'])->assertHasActionErrors(['description' => 'max']);
    expect($this->rota->fresh()->name)->toBe($name);
});

it('does not let a forced non-manager rename a rota', function () {
    $member = User::factory()->create();
    Members::add($this->section, $member);
    $name = $this->rota->name;

    $page = Livewire::actingAs($member)->test(RotaPage::class, ['slug' => $this->section->slug, 'rota' => $this->rota->id])
        ->mountAction('settings');
    expect($page->instance()->mountedActions)->toBe([]);
    expect($this->rota->fresh()->name)->toBe($name);
});

it('validates details in the builder', function () {
    app(RotaBuilder::class)->updateDetails($this->rota, ' ', null);
})->throws(InvalidArgumentException::class);
