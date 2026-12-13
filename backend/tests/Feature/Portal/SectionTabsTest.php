<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionPage;
use App\Models\Page;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->member = User::factory()->create();
    $this->member->portalSections()->attach($this->section, ['role' => PortalRole::Member->value]);
});

function tabsFor(User $user, PortalSection $section, array $params = [])
{
    return Livewire::actingAs($user)->withQueryParams($params)->test(SectionPage::class, ['slug' => $section->slug]);
}

it('labels the website tab with the site name', function () {
    SiteSetting::current()->update(['site_name' => 'Grace Church']);
    $this->section->pages()->attach(Page::factory()->create());

    expect(tabsFor($this->member, $this->section)->instance()->tabs())->toBe(['website' => 'Grace Church']);
});

it('falls back to the site url host, then Website', function () {
    SiteSetting::current()->update(['site_name' => null]);
    config(['portal.site_url' => 'https://www.example.org/path']);
    $this->section->pages()->attach(Page::factory()->create());

    expect(tabsFor($this->member, $this->section)->instance()->tabs())->toBe(['website' => 'www.example.org']);

    config(['portal.site_url' => '']);
    expect(tabsFor($this->member, $this->section)->instance()->tabs())->toBe(['website' => 'Website']);
});

it('defaults to the website tab when both tabs show', function () {
    $this->section->pages()->attach(Page::factory()->create(['title' => 'Alpha Page']));
    Rota::factory()->for($this->section, 'section')->published()->create(['name' => 'Band rota']);

    $page = tabsFor($this->member, $this->section);
    expect(array_keys($page->instance()->tabs()))->toBe(['website', 'rotas']);
    $page->assertSet('tab', 'website')->assertSee('Alpha Page')->assertDontSee('Band rota');

    $page->call('selectTab', 'rotas')->assertSet('tab', 'rotas')->assertSee('Band rota')->assertDontSee('Alpha Page');
});

it('defaults to the website tab when there are no visible rotas', function () {
    $this->section->pages()->attach(Page::factory()->create(['title' => 'Alpha Page']));
    Rota::factory()->for($this->section, 'section')->create(['name' => 'Hidden draft']);

    tabsFor($this->member, $this->section)->assertSet('tab', 'website')->assertSee('Alpha Page')->assertDontSee('Hidden draft');
});

it('shows the Rotas tab to a manager with no rotas and no website tab without pages', function () {
    $admin = User::factory()->create();
    $admin->portalSections()->attach($this->section, ['role' => PortalRole::Admin->value]);

    $page = tabsFor($admin, $this->section);
    expect(array_keys($page->instance()->tabs()))->toBe(['rotas']);
    $page->assertSet('tab', 'rotas')->assertDontSee('This application is under construction.');
});

it('shows the placeholder when neither tab has content', function () {
    $page = tabsFor($this->member, $this->section);
    expect($page->instance()->tabs())->toBe([]);
    $page->assertSee('This application is under construction.');
});

it('resets an invalid tab from the url and from updates', function () {
    $this->section->pages()->attach(Page::factory()->create());
    Rota::factory()->for($this->section, 'section')->published()->create();

    tabsFor($this->member, $this->section, ['tab' => 'bogus'])->assertSet('tab', 'website');
    tabsFor($this->member, $this->section, ['tab' => 'rotas'])->assertSet('tab', 'rotas');
    tabsFor($this->member, $this->section)->set('tab', 'nope')->assertSet('tab', 'website');
});

it('renders the tab nav only when more than one tab is shown', function () {
    $this->section->pages()->attach(Page::factory()->create());
    $this->actingAs($this->member)->get('http://portal.hzk.test/sections/'.$this->section->slug)->assertDontSee('portal-rota-tabs', false);

    Rota::factory()->for($this->section, 'section')->published()->create();
    $this->actingAs($this->member)->get('http://portal.hzk.test/sections/'.$this->section->slug)->assertSee('portal-rota-tabs', false);
});
