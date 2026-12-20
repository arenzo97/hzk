<?php

namespace Tests\Feature\Calendar\AgendaSharePageTest;

use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Tests\Support\Members;

const AS_HOST = 'http://portal.hzk.test';

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Europe/London'));
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->creator = User::factory()->create(['email' => 'secret-creator@example.test']);
    Members::add($this->music, $this->creator, PortalRole::Member);
    $this->entry = CalendarEntry::factory()->create(['date' => '2027-01-10', 'title' => 'Sunday Service']);
    $this->entry->sections()->attach([$this->music->id, $this->media->id]);
    $this->share = fn (?PortalSection $s = null, string $from = '2027-01-03', string $to = '2027-01-24') => app(AgendaShares::class)->create(
        $this->creator, $s ?? $this->music, CarbonImmutable::parse($from, 'Europe/London'), CarbonImmutable::parse($to, 'Europe/London'),
    );
});

function asText(PortalSection $section, string $name, string $body, array $sharedWith, CalendarEntry $entry): void
{
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => 5]);
    $module->sharedWith()->attach(array_map(fn ($s) => $s->id, $sharedWith));
    CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => $body]);
}

function asAssign(Rota $rota, CalendarEntry $entry, string $role, string $name): void
{
    RotaPublishedAssignment::create([
        'rota_id' => $rota->id, 'calendar_entry_id' => $entry->id, 'date' => $entry->date->format('Y-m-d'), 'label' => 'x',
        'role_name' => $role, 'role_sort' => 1, 'person_name' => $name, 'person_id' => null, 'note' => null,
    ]);
}

it('shows the shared agenda without signing in', function () {
    asText($this->media, 'Setup', '<p>Shared setup text</p>', [$this->music], $this->entry);
    asText($this->media, 'Private', '<p>Unshared text</p>', [], $this->entry);
    asAssign(Rota::factory()->published()->create(['portal_section_id' => $this->music->id]), $this->entry, 'Bass', 'Published Pat');
    asAssign(Rota::factory()->create(['portal_section_id' => $this->music->id]), $this->entry, 'Drums', 'Draft Dan');
    $share = ($this->share)();

    $this->get(AS_HOST.'/agenda/'.$share->token)->assertOk()
        ->assertSee('Music agenda')
        ->assertSee('03/01/27 – 24/01/27')
        ->assertSee('January 2027')
        ->assertSee('Sunday Service')
        ->assertSee('Published Pat')
        ->assertSee('Shared setup text')
        ->assertSee('View in portal')
        ->assertSee('Copy text')
        ->assertSee('/sections/'.$this->music->slug)
        ->assertDontSee('Unshared text')
        ->assertDontSee('Draft Dan')
        ->assertDontSee('secret-creator@example.test');
});

it('says so when nothing is on the calendar', function () {
    $share = ($this->share)($this->music, '2027-02-01', '2027-02-10');

    $this->get(AS_HOST.'/agenda/'.$share->token)->assertOk()->assertSee('Nothing on the calendar for these dates.');
});

it('404s dead links', function () {
    $this->get(AS_HOST.'/agenda/nope')->assertNotFound();

    $revoked = ($this->share)();
    app(AgendaShares::class)->revoke($this->creator, $revoked);
    $this->get(AS_HOST.'/agenda/'.$revoked->token)->assertNotFound();

    $inactive = ($this->share)($this->music);
    $this->music->update(['is_active' => false]);
    $this->get(AS_HOST.'/agenda/'.$inactive->token)->assertNotFound();
    $this->music->update(['is_active' => true]);

    $expiring = ($this->share)();
    $this->get(AS_HOST.'/agenda/'.$expiring->token)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-02-24 10:00', 'Europe/London'));
    $this->get(AS_HOST.'/agenda/'.$expiring->token)->assertNotFound();
});

it('404s a rota view token', function () {
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    $token = app(PublicShares::class)->create($rota, $this->creator, 'public_rota')->token;

    $this->get(AS_HOST.'/agenda/'.$token)->assertNotFound();
});

it('escapes entry titles', function () {
    $this->entry->update(['title' => '<b>Hi</b>']);
    $share = ($this->share)();

    $this->get(AS_HOST.'/agenda/'.$share->token)->assertOk()
        ->assertSee('&lt;b&gt;Hi&lt;/b&gt;', false)
        ->assertDontSee('<b>Hi</b>', false);
});

it('is read-only', function () {
    asText($this->music, 'Notes', '<p>Hello</p>', [], $this->entry);
    $share = ($this->share)();

    $this->get(AS_HOST.'/agenda/'.$share->token)->assertOk()
        ->assertDontSee('wire:click', false)
        ->assertDontSee('openEntry', false);
});

it('is throttled', function () {
    expect(Route::getRoutes()->getByName('filament.portal.public-agenda')->gatherMiddleware())->toContain('throttle:60,1');
});

it('uses the portal favicon on public pages', function () {
    $share = ($this->share)();
    $this->get(AS_HOST.'/agenda/'.$share->token)->assertOk()->assertDontSee('rel="icon"', false);

    $favicon = \App\Models\Asset::create([
        'title' => 'Icon',
        'file_path' => \Illuminate\Http\UploadedFile::fake()->image('icon.png', 20, 20)->store('assets', 'public'),
    ]);
    \App\Models\SiteSetting::current()->update(['favicon_asset_id' => $favicon->id]);

    $this->get(AS_HOST.'/agenda/'.$share->token)->assertSee('<link rel="icon" href="'.\App\Portal\PortalBranding::faviconUrl().'">', false);
});
