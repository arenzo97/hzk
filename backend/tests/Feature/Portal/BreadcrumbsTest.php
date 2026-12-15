<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\CalendarManager;
use App\Filament\Portal\Pages\Home;
use App\Filament\Portal\Pages\RotaPage;
use App\Filament\Portal\Pages\SectionMembersPage;
use App\Filament\Portal\Pages\SectionPage;
use App\Filament\Portal\Pages\SectionRotasPage;
use App\Filament\Portal\Pages\Support;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create(['name' => 'Choir <b>Team</b>']);
    $this->admin = User::factory()->create();
    Members::add($this->section, $this->admin, PortalRole::Admin);
    $this->rota = Rota::factory()->for($this->section, 'section')->published()->create(['name' => 'Sunday rota']);
    $this->slug = ['slug' => $this->section->slug];
});

function crumbs($test): array
{
    return $test->instance()->getBreadcrumbs();
}

function expectTrail(array $crumbs, array $labels): void
{
    expect(array_values($crumbs))->toBe($labels);
    expect(array_key_last($crumbs))->toBeInt();
    expect(array_filter(array_slice($crumbs, 0, -1, true), 'is_int'))->toBeEmpty();
}

it('has no breadcrumbs on the home page', function () {
    expect(crumbs(Livewire::actingAs($this->admin)->test(Home::class)))->toBe([]);
});

it('trails Home > Section on the section page', function () {
    $t = Livewire::actingAs($this->admin)->test(SectionPage::class, $this->slug);
    expectTrail(crumbs($t), ['Home', 'Choir <b>Team</b>']);
    expect(array_key_first(crumbs($t)))->toBe(Home::getUrl());
});

it('trails Home > Section > Rotas', function () {
    $t = Livewire::actingAs($this->admin)->test(SectionRotasPage::class, $this->slug);
    expectTrail(crumbs($t), ['Home', 'Choir <b>Team</b>', 'Rotas']);
    expect(array_keys(crumbs($t))[1])->toBe(SectionPage::getUrl($this->slug));
});

it('trails Home > Section > Rotas > Rota > Step for a manager', function () {
    $t = Livewire::actingAs($this->admin)->test(RotaPage::class, $this->slug + ['rota' => $this->rota->id]);
    expectTrail(crumbs($t), ['Home', 'Choir <b>Team</b>', 'Rotas', 'Sunday rota', 'Dates']);
    expect(array_keys(crumbs($t))[2])->toBe(SectionRotasPage::getUrl($this->slug));
    expect(array_keys(crumbs($t))[3])->toBe(RotaPage::urlFor($this->section, $this->rota));
});

it('trails Home > Section > Members', function () {
    $t = Livewire::actingAs($this->admin)->test(SectionMembersPage::class, $this->slug);
    expectTrail(crumbs($t), ['Home', 'Choir <b>Team</b>', 'Members']);
});

it('trails Home > Calendar', function () {
    $role = Role::firstOrCreate(['name' => 'calendar-manager', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));
    $user = User::factory()->create()->assignRole($role);

    expectTrail(crumbs(Livewire::actingAs($user)->test(CalendarManager::class)), ['Home', 'Calendar']);
});

it('trails Home > Support', function () {
    expectTrail(crumbs(Livewire::actingAs($this->admin)->test(Support::class)), ['Home', 'Support']);
});

it('renders escaped, with a link on every crumb but the last', function () {
    $html = Livewire::actingAs($this->admin)->test(SectionRotasPage::class, $this->slug)->html();

    expect($html)->toContain('fi-breadcrumbs')
        ->toContain('Choir &lt;b&gt;Team&lt;/b&gt;')
        ->not->toContain('Choir <b>Team</b>');

    preg_match('/<nav[^>]*fi-breadcrumbs.*?<\/nav>/s', $html, $m);
    expect(substr_count($m[0], '<a'))->toBe(2)->and(substr_count($m[0], '<span'))->toBe(1);
});
