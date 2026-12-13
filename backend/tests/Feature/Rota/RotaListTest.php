<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionRotasPage;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Rotas\RotaBuilder;
use Filament\Facades\Filament;
use Livewire\Livewire;

const ROTA_LIST_URL = 'http://portal.hzk.test';

function rotaMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    $user->portalSections()->attach($section, ['role' => $role->value]);

    return $user;
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
});

it('shows a member published rotas and open availability, not plain drafts', function () {
    $section = PortalSection::factory()->create();
    Rota::factory()->for($section, 'section')->published()->create(['name' => 'Band rota']);
    Rota::factory()->for($section, 'section')->create(['name' => 'Secret draft']);
    Rota::factory()->for($section, 'section')->create(['name' => 'Asking draft', 'availability_open' => true]);
    Rota::factory()->published()->create(['name' => 'Other section rota']);

    $this->actingAs(rotaMember($section))->get(ROTA_LIST_URL.'/sections/'.$section->slug.'/rotas')
        ->assertOk()
        ->assertSee('Band rota')
        ->assertSee('Asking draft')
        ->assertSee('Give your availability')
        ->assertDontSee('Secret draft')
        ->assertDontSee('Other section rota')
        ->assertDontSee('New rota');
});

it('shows a manager drafts with a badge and links to the rota page', function () {
    $section = PortalSection::factory()->create();
    $draft = Rota::factory()->for($section, 'section')->create(['name' => 'Secret draft']);

    $this->actingAs(rotaMember($section, PortalRole::Admin))->get(ROTA_LIST_URL.'/sections/'.$section->slug.'/rotas')
        ->assertOk()
        ->assertSee('Secret draft')
        ->assertSee('Draft')
        ->assertSee('/sections/'.$section->slug.'/rotas/'.$draft->id);
});

it('answers 404 to a non-member', function () {
    $section = PortalSection::factory()->create();

    $this->actingAs(rotaMember(PortalSection::factory()->create()))
        ->get(ROTA_LIST_URL.'/sections/'.$section->slug.'/rotas')->assertNotFound();
});

it('lets a manager create a rota without roles', function () {
    $section = PortalSection::factory()->create();

    Livewire::actingAs(rotaMember($section, PortalRole::Admin))
        ->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => 'Sunday', 'description' => 'Weekly'])
        ->assertHasNoActionErrors();

    $rota = Rota::query()->where('name', 'Sunday')->firstOrFail();
    expect($rota->portal_section_id)->toBe($section->id)->and($rota->roles)->toHaveCount(0);
});

it('lets a manager create a rota with roles', function () {
    $section = PortalSection::factory()->create();

    Livewire::actingAs(rotaMember($section, PortalRole::Admin))
        ->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => 'Band', 'roles' => [['name' => 'Keys', 'tags' => ['Piano']]]])
        ->assertHasNoActionErrors();

    $rota = Rota::query()->where('name', 'Band')->firstOrFail();
    expect($rota->roles->pluck('name')->all())->toBe(['Keys'])->and($rota->roles->first()->suggested_tags)->toBe(['piano']);
});

it('requires a name of at most 120 characters', function () {
    $section = PortalSection::factory()->create();
    $admin = rotaMember($section, PortalRole::Admin);

    Livewire::actingAs($admin)->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => ''])->assertHasActionErrors(['name' => 'required']);
    Livewire::actingAs($admin)->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => str_repeat('a', 121)])->assertHasActionErrors(['name' => 'max']);
    expect(Rota::query()->count())->toBe(0);
});

it('hides New from an ordinary member and refuses a direct call', function () {
    $section = PortalSection::factory()->create();

    $page = Livewire::actingAs(rotaMember($section))->test(SectionRotasPage::class, ['slug' => $section->slug]);

    $page->assertActionHidden('newRota')
        ->call('mountAction', 'newRota')
        ->set('mountedActions.0.data.name', 'Sneaky')
        ->call('callMountedAction');
    expect(Rota::query()->count())->toBe(0);
});

it('shows the Rotas header action and strip only when rotas are visible or manageable', function () {
    $section = PortalSection::factory()->create();
    $member = rotaMember($section);
    $url = ROTA_LIST_URL.'/sections/'.$section->slug;

    $this->actingAs($member)->get($url)->assertOk()->assertDontSee('/rotas')->assertDontSee('portal-rota-strip');

    Rota::factory()->for($section, 'section')->create(['name' => 'Hidden draft']);
    $this->actingAs($member)->get($url)->assertDontSee('/rotas')->assertDontSee('Hidden draft');

    Rota::factory()->for($section, 'section')->published()->create(['name' => 'Band rota']);
    $this->actingAs($member)->get($url)->assertSee('/sections/'.$section->slug.'/rotas')->assertSee('portal-rota-strip')->assertSee('Band rota');

    $manager = rotaMember(PortalSection::factory()->create(['slug' => 'other']), PortalRole::Admin);
    $this->actingAs($manager)->get(ROTA_LIST_URL.'/sections/other')->assertSee('/sections/other/rotas')->assertDontSee('portal-rota-strip');
});

it('shows the summary line and description, escaped, in the list and the section strip', function () {
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->published()->create(['name' => 'Band', 'description' => '<b>Bold</b> plan']);
    RotaDate::factory()->for($rota)->create(['date' => '2026-03-01']);
    RotaDate::factory()->for($rota)->create(['date' => '2026-03-08']);
    $member = rotaMember($section);

    foreach (['/rotas', ''] as $suffix) {
        $page = $this->actingAs($member)->get(ROTA_LIST_URL.'/sections/'.$section->slug.$suffix);
        $page->assertOk()->assertSee('Every Sunday', false)->assertSee('&lt;b&gt;Bold&lt;/b&gt; plan', false)->assertDontSee('<b>Bold</b>', false);
    }
});

it('refuses a copy source from another section with a field error', function () {
    $section = PortalSection::factory()->create();

    Livewire::actingAs(rotaMember($section, PortalRole::Admin))
        ->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => 'Copy', 'copy_roles_from' => Rota::factory()->create()->id])
        ->assertHasActionErrors(['copy_roles_from']);

    expect(Rota::query()->where('name', 'Copy')->exists())->toBeFalse();
});

it('creates a rota copying roles from another rota', function () {
    $section = PortalSection::factory()->create();
    $source = Rota::factory()->for($section, 'section')->create();
    app(RotaBuilder::class)->addRole($source, 'Keys', ['Piano']);

    Livewire::actingAs(rotaMember($section, PortalRole::Admin))
        ->test(SectionRotasPage::class, ['slug' => $section->slug])
        ->callAction('newRota', ['name' => 'Copy', 'copy_roles_from' => $source->id])
        ->assertHasNoActionErrors();

    expect(Rota::query()->where('name', 'Copy')->firstOrFail()->roles->pluck('name')->all())->toBe(['Keys']);
});
