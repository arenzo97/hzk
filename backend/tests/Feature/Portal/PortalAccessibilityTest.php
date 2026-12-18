<?php

namespace Tests\Feature\Portal\PortalAccessibilityTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\PublicRota;
use App\Livewire\Portal\RotaBuildGrid;
use App\Livewire\Portal\RotaMonthGrid;
use App\Livewire\Portal\SectionCalendar;
use App\Livewire\Portal\SectionCalendarSettings;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalBranding;
use App\Portal\Shares\PublicShares;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\Support\Members;

/*
 * Accessibility hooks for the members' portal and the public rota page: accessible names, live regions, focus
 * targets and non-drag reordering. Presentation only; behaviour and authorisation are covered next to each component.
 */

function a11yMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function a11yCss(): string
{
    return (string) file_get_contents(public_path('css/portal.css'));
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['availability_open' => true]);
    $this->admin = a11yMember($this->section, PortalRole::Admin);
    $this->entry = CalendarEntry::factory()->create(['date' => '2026-12-10', 'title' => 'Carol service', 'starts_at' => '10:30']);
    $this->entry->sections()->attach($this->section->id);
    Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])
        ->call('toggleEntry', $this->entry->id);
    $this->date = $this->rota->dates()->firstOrFail();
});

afterEach(fn () => Carbon::setTestNow());

it('names each availability chip with its date, entry and answer, and drops the invalid grid role', function () {
    $grid = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability']);

    expect($grid->html())->toContain('aria-label="Thursday 10 December, 10:30 Carol service, No answer"')
        ->not->toContain('role="grid"');

    $grid->call('answer', $this->date->id);

    expect($grid->html())->toContain('aria-label="Thursday 10 December, 10:30 Carol service, Available"');
});

it('adds the lock reason to a locked chip\'s name', function () {
    $this->rota->update(['availability_open' => false]);

    $html = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])->html();

    expect($html)->toContain('aria-label="Thursday 10 December, 10:30 Carol service, No answer, Collection closed"');
});

it('names Dates-mode chips with their date and keeps aria-pressed', function () {
    $html = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])->html();

    expect($html)->toContain('aria-label="Thursday 10 December, 10:30 Carol service"')
        ->toContain('aria-pressed="true"')
        ->not->toContain('role="grid"');
});

it('announces a member\'s answer change in a persistent polite live region', function () {
    $grid = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability']);

    expect($grid->html())->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*</p>#');

    $grid->call('answer', $this->date->id);
    expect($grid->html())->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*Thursday 10 December, 10:30 Carol service: Available\s*</p>#');

    $grid->call('answer', $this->date->id)->call('answer', $this->date->id);
    expect($grid->html())->toContain('Thursday 10 December, 10:30 Carol service: No answer');
});

it('puts the date into the section calendar month chips', function () {
    $html = Livewire::actingAs($this->admin)->test(SectionCalendar::class, ['sectionSlug' => $this->section->slug])
        ->set('view', 'month')->html();

    expect($html)->toContain('<span class="sr-only">Thursday 10 December, </span>');
});

describe('public rota page', function () {
    beforeEach(function () {
        $this->guest = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina', 'last_name' => 'Guest']));
        $this->token = app(PublicShares::class)->create($this->rota, $this->admin, 'public_rota')->token;
    });

    it('keeps the notice and the announcement regions in the page before anything happens', function () {
        $html = Livewire::test(PublicRota::class, ['token' => $this->token])->html();

        expect($html)->toMatch('#<p class="portal-public__hint portal-public__notice" role="status">\s*</p>#')
            ->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*</p>#');
    });

    it('moves focus to the new view\'s heading and announces it after a pick and after Not you', function () {
        $page = Livewire::test(PublicRota::class, ['token' => $this->token]);
        expect($page->html())->toContain('<h2 id="public-rota-who" tabindex="-1">Who are you?</h2>');

        $page->call('pick', $this->guest->id)->assertDispatched('portal-focus', id: 'public-rota-person');
        expect($page->html())->toContain('<h2 id="public-rota-person" tabindex="-1">Gina Guest</h2>')
            ->toContain('Showing availability for Gina Guest');

        $page->call('back')->assertDispatched('portal-focus', id: 'public-rota-who');
        expect($page->html())->toContain('<h2 id="public-rota-who" tabindex="-1">Who are you?</h2>')
            ->toContain('Choose who you are');
        expect($page->html())->toContain('x-on:portal-focus.window');
    });

    it('announces the answer after a cycle and names the chip with the date', function () {
        $page = Livewire::test(PublicRota::class, ['token' => $this->token])->call('pick', $this->guest->id)
            ->set('year', 2026)->set('month', 12);

        expect($page->html())->toContain('aria-label="Thursday 10 December, 10:30 Carol service, No answer"');

        $page->call('cycle', $this->date->id);

        expect($page->html())->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*Thursday 10 December, 10:30 Carol service: Available\s*</p>#')
            ->toContain('aria-label="Thursday 10 December, 10:30 Carol service, Available"');
    });
});

it('offers Move up and Move down for calendar modules, disabled at the ends', function () {
    $rotaModule = $this->section->modules()->orderBy('sort')->firstOrFail();
    $setlist = CalendarModule::create(['portal_section_id' => $this->section->id, 'kind' => 'text', 'name' => 'Setlist', 'sort' => 5]);

    $settings = Livewire::actingAs($this->admin)->test(SectionCalendarSettings::class, ['sectionSlug' => $this->section->slug]);
    $html = $settings->html();

    expect($html)->toMatch('#<button[^>]*disabled[^>]*aria-label="Move '.$rotaModule->name.' up"|<button[^>]*aria-label="Move '.$rotaModule->name.' up"[^>]*disabled#')
        ->toMatch('#<button[^>]*disabled[^>]*aria-label="Move Setlist down"|<button[^>]*aria-label="Move Setlist down"[^>]*disabled#')
        ->toContain('$wire.move('.$setlist->id.', -1)')
        ->toContain('$wire.move('.$rotaModule->id.', 1)');

    $settings->call('move', $setlist->id, -1);
    expect($this->section->modules()->orderBy('sort')->pluck('id')->all())->toBe([$setlist->id, $rotaModule->id])
        ->and($settings->html())->toContain('Setlist moved to position 1 of 2');

    $settings->call('move', $setlist->id, -1);
    expect($this->section->modules()->orderBy('sort')->pluck('id')->all())->toBe([$setlist->id, $rotaModule->id]);
});

it('refuses module moves from members', function () {
    $member = a11yMember($this->section);
    $setlist = CalendarModule::create(['portal_section_id' => $this->section->id, 'kind' => 'text', 'name' => 'Setlist', 'sort' => 5]);

    Livewire::actingAs($member)->test(SectionCalendarSettings::class, ['sectionSlug' => $this->section->slug])->assertForbidden();
    expect($this->section->modules()->orderBy('sort')->pluck('id')->last())->toBe($setlist->id);
});

it('offers Move up and Move down for rota roles, which reorders the role columns', function () {
    $lead = RotaRole::factory()->for($this->rota)->create(['name' => 'Lead', 'sort' => 1]);
    $sound = RotaRole::factory()->for($this->rota)->create(['name' => 'Sound', 'sort' => 2]);

    $grid = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id]);
    $html = $grid->html();

    expect($html)->toMatch('#<button[^>]*disabled[^>]*aria-label="Move Lead up"|<button[^>]*aria-label="Move Lead up"[^>]*disabled#')
        ->toMatch('#<button[^>]*disabled[^>]*aria-label="Move Sound down"|<button[^>]*aria-label="Move Sound down"[^>]*disabled#')
        ->toContain('$wire.moveRole('.$sound->id.', -1)');

    $grid->call('moveRole', $sound->id, -1);
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$sound->id, $lead->id]);

    $grid->call('moveRole', $lead->id, 1);
    expect($this->rota->roles()->orderBy('sort')->pluck('id')->all())->toBe([$sound->id, $lead->id]);
});

it('shows a visible You label on the highlighted person badge', function () {
    $html = Blade::render('<x-portal.person-badge :name="\'Jane Doe\'" :highlight="true" />');

    expect($html)->toContain('<span class="portal-person__you" aria-hidden="true">You</span>');
});

it('gives portal.css a global sr-only rule and no invalid rgb(var()) colours', function () {
    $css = a11yCss();

    expect($css)->toMatch('/^\.sr-only\s*\{[^}]*clip: rect\(0, 0, 0, 0\)/m')
        ->not->toContain('.portal-build .sr-only')
        ->not->toContain('.portal-review .sr-only')
        ->not->toContain('.portal-person .sr-only')
        ->not->toContain('rgb(var(');
});

it('keeps the answers summary readable to screen readers on narrow screens', function () {
    expect(a11yCss())->not->toMatch('/\.portal-answers__long\s*\{\s*display:\s*none/');
});

it('keeps the column move controls visible on touch', function () {
    expect(a11yCss())->not->toMatch('/\.portal-roles__move[^{]*\{[^}]*display:\s*none/');
});

it('keeps white text on the portal accent at 4.5:1 or more for any accent colour', function (string $accent) {
    expect(PortalBranding::textOnAccentContrast($accent))->toBeGreaterThanOrEqual(4.5);
})->with(['#4b1d3f', '#ffffff', '#ffff00', '#00ffff', '#00ff00', '#ff00ff', '#14b8a6', '#06b6d4', '#808080']);

it('uses the dark accent shade behind white text', function () {
    $css = a11yCss();

    expect($css)->not->toMatch('/background:\s*var\(--primary-(500|600)[^)]*\);\s*color:\s*#fff/');
});
