<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionPage;
use App\Livewire\Portal\SectionCalendar;
use App\Models\Page;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->member = User::factory()->create();
    Members::add($this->section, $this->member);
});

function tabsFor(User $user, PortalSection $section, array $params = [])
{
    return Livewire::actingAs($user)->withQueryParams($params)->test(SectionPage::class, ['slug' => $section->slug]);
}

it('labels the website tab with the site name', function () {
    SiteSetting::current()->update(['site_name' => 'Grace Church']);
    $this->section->pages()->attach(Page::factory()->create());

    expect(tabsFor($this->member, $this->section)->instance()->tabs())->toBe(['website' => 'Grace Church', 'calendar' => 'Calendar']);
});

it('falls back to the site url host, then Website', function () {
    SiteSetting::current()->update(['site_name' => null]);
    config(['portal.site_url' => 'https://www.example.org/path']);
    $this->section->pages()->attach(Page::factory()->create());

    expect(tabsFor($this->member, $this->section)->instance()->tabs()['website'])->toBe('www.example.org');

    config(['portal.site_url' => '']);
    expect(tabsFor($this->member, $this->section)->instance()->tabs()['website'])->toBe('Website');
});

it('defaults to the website tab when it shows', function () {
    $this->section->pages()->attach(Page::factory()->create(['title' => 'Alpha Page']));

    $page = tabsFor($this->member, $this->section);
    expect(array_keys($page->instance()->tabs()))->toBe(['website', 'calendar']);
    $page->assertSet('tab', 'website')->assertSee('Alpha Page')->assertDontSeeLivewire(SectionCalendar::class);

    $page->call('selectTab', 'calendar')->assertSet('tab', 'calendar')->assertSeeLivewire(SectionCalendar::class)->assertDontSee('Alpha Page');
});

it('has no Rotas tab but keeps the Rotas header button', function () {
    $admin = User::factory()->create();
    Members::add($this->section, $admin, PortalRole::Admin);
    Rota::factory()->for($this->section, 'section')->published()->create(['name' => 'Band rota']);

    $page = tabsFor($admin, $this->section);
    expect(array_keys($page->instance()->tabs()))->toBe(['calendar', 'calendar-settings']);
    $page->assertSet('tab', 'calendar')->assertActionVisible('rotas');

    tabsFor($this->member, $this->section, ['tab' => 'rotas'])->assertSet('tab', 'calendar')->assertActionVisible('rotas');
});

it('resets an invalid tab from the url and from updates', function () {
    $this->section->pages()->attach(Page::factory()->create());

    tabsFor($this->member, $this->section, ['tab' => 'bogus'])->assertSet('tab', 'website');
    tabsFor($this->member, $this->section, ['tab' => 'calendar'])->assertSet('tab', 'calendar');
    tabsFor($this->member, $this->section, ['tab' => 'calendar-settings'])->assertSet('tab', 'website');
    tabsFor($this->member, $this->section)->set('tab', 'nope')->assertSet('tab', 'website');
});

it('renders the tab nav only when more than one tab is shown', function () {
    $this->actingAs($this->member)->get('http://portal.hzk.test/sections/'.$this->section->slug)->assertOk()->assertDontSee('portal-rota-tabs', false);

    $this->section->pages()->attach(Page::factory()->create());
    $this->actingAs($this->member)->get('http://portal.hzk.test/sections/'.$this->section->slug)->assertOk()->assertSee('portal-rota-tabs', false);
});
