<?php

namespace Tests\Feature\Portal\PortalAccessibilityTest;

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\Home;
use App\Filament\Portal\Pages\RotaPage;
use App\Filament\Portal\Pages\SectionPage;
use App\Livewire\Portal\PublicRota;
use App\Livewire\Portal\RotaAvailabilityTable;
use App\Livewire\Portal\RotaBuildGrid;
use App\Livewire\Portal\RotaMonthGrid;
use App\Livewire\Portal\RotaReview;
use App\Livewire\Portal\SectionCalendar;
use App\Livewire\Portal\SectionCalendarSettings;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\Page;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalBranding;
use App\Portal\Rotas\RotaPublisher;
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

it('gives the shared agenda page one h1, a named copy button and a polite status', function () {
    $share = app(\App\Portal\Calendar\AgendaShares::class)->create($this->admin, $this->section, \Carbon\CarbonImmutable::parse('2026-12-01'), \Carbon\CarbonImmutable::parse('2026-12-31'));
    $html = $this->get('http://portal.hzk.test/agenda/'.$share->token)->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('#</svg>\s*Copy text\s*</button>#')
        ->toMatch('#<span class="sr-only" role="status" aria-live="polite"#');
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

describe('moderate pass', function () {
    beforeEach(function () {
        $this->rotaParams = ['slug' => $this->section->slug, 'rota' => (string) $this->rota->id];
        $this->gina = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina', 'last_name' => 'Guest']));
        $this->sound = RotaRole::factory()->for($this->rota)->create(['name' => 'Sound', 'sort' => 1]);
    });

    it('M1: marks up the section and rota view switchers as navigation with aria-current, not half-built tabs', function () {
        $this->section->pages()->attach(Page::factory()->create());
        $section = Livewire::actingAs($this->admin)->test(SectionPage::class, ['slug' => $this->section->slug])->html();

        expect($section)->toContain('<nav class="portal-rota-tabs" aria-label="Section views">')
            ->toContain('aria-current="page"')
            ->not->toContain('role="tablist"')
            ->not->toContain('role="tab"');

        app(RotaPublisher::class)->publish($this->rota, false);
        $rota = Livewire::actingAs(a11yMember($this->section))->test(RotaPage::class, $this->rotaParams)->html();

        expect($rota)->toContain('<nav class="portal-rota-tabs" aria-label="Rota views">')
            ->toContain('aria-current="page"')
            ->not->toContain('role="tablist"');
    });

    it('M2: moves focus to the current step after Next, Back or a step change, and names Next by its visible text', function () {
        $page = Livewire::actingAs($this->admin)->test(RotaPage::class, $this->rotaParams);

        expect($page->html())->toContain('x-on:portal-focus.window')
            ->toMatch('#id="rota-current-step"[^>]*aria-current="step"|aria-current="step"[^>]*id="rota-current-step"#')
            ->toContain('aria-label="Next: Availability (step 2 of 4)"');

        $page->call('nextStep')->assertDispatched('portal-focus', id: 'rota-current-step');
        expect($page->html())->toContain('aria-label="Back: Dates (step 1 of 4)"');

        $page->call('previousStep')->assertDispatched('portal-focus', id: 'rota-current-step');
        $page->call('selectTab', 'build')->assertDispatched('portal-focus', id: 'rota-current-step');
    });

    it('M3: names the build grid controls with their role and date, and announces assignments', function () {
        $grid = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id]);

        expect($grid->html())->toContain('aria-label="Add to Sound, Thu 10 Dec"')
            ->toContain('aria-label="Mark complete, Thu 10 Dec"');

        $grid->call('assign', $this->date->id, $this->sound->id, $this->gina->id);

        expect($grid->html())->toContain('aria-label="Remove Gina Guest from Sound, Thu 10 Dec"')
            ->toMatch('#role="status" aria-live="polite">\s*Gina Guest added to Sound, Thu 10 Dec\s*</p>#');

        $grid->call('unassign', $this->date->id, $this->sound->id, $this->gina->id);
        expect($grid->html())->toContain('Gina Guest removed from Sound, Thu 10 Dec');

        $grid->call('toggleComplete', $this->date->id);
        expect($grid->html())->toContain('Thu 10 Dec marked complete')
            ->toContain('aria-label="Mark incomplete, Thu 10 Dec"');
    });

    it('M4: gives the build mini calendar a group role, full-date names and a focus move', function () {
        $html = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->html();

        expect($html)->toContain('class="portal-minical" role="group" aria-label="Rota status calendar"')
            ->toContain('aria-label="Thursday 10 December, Carol service: Not started"')
            ->toContain('focus({ preventScroll: true })');
    });

    it('M7: keeps focus outlines visible on the range buttons and the add-entry fill', function () {
        $css = a11yCss();

        expect($css)->toMatch('/\.portal-upcoming__range button:focus-visible\s*\{[^}]*outline: 2px solid currentColor/')
            ->toMatch('/\.portal-month__fill:focus-visible\s*\{[^}]*outline-offset: -3px/');
    });

    it('M8: writes the warning text out and keeps the marker at full strength', function () {
        $html = Blade::render('<x-portal.warn-icon label="No one on Sound" />');

        expect($html)->toContain('<span class="portal-review__warn-text">No one on Sound</span>')
            ->not->toContain('title=')
            ->not->toContain('role="img"');
        expect(a11yCss())->not->toMatch('/\.portal-review__warn\s*\{[^}]*opacity/')
            ->not->toMatch('/\.portal-review__warn-text[^{]*\{\s*display:\s*none/');
    });

    it('M9: announces month changes in every month bar', function () {
        $titles = [
            Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability'])->html(),
            Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'dates'])->html(),
            Livewire::actingAs($this->admin)->test(SectionCalendar::class, ['sectionSlug' => $this->section->slug])->set('view', 'month')->html(),
            Livewire::actingAs($this->admin)->test(RotaReview::class, ['rotaId' => $this->rota->id])->call('setView', 'calendar')->html(),
            Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->html(),
        ];

        foreach ($titles as $html) {
            expect($html)->toMatch('#<strong class="portal-month__title" aria-live="polite" aria-atomic="true">#');
        }
    });

    it('M9: announces Copied for both share links', function () {
        app(PublicShares::class)->create($this->rota, $this->admin, PublicShares::PUBLIC_ROTA);
        $live = '<span class="sr-only" role="status" aria-live="polite" x-text="copied ? \'Link copied\' : \'\'"></span>';
        // The public link now sits in the "Share availability link" modal.
        Livewire::actingAs($this->admin)->withQueryParams(['tab' => 'availability'])->test(RotaPage::class, $this->rotaParams)
            ->mountAction('shareAvailability')->assertMountedActionModalSeeHtml([$live, 'aria-label="Public link"']);

        app(RotaPublisher::class)->publish($this->rota, false);
        app(PublicShares::class)->create($this->rota, $this->admin);
        $publish = Livewire::actingAs($this->admin)->withQueryParams(['tab' => 'publish'])->test(RotaPage::class, $this->rotaParams)->html();

        expect($publish)->toContain($live)->toContain('aria-label="Share link"');
    });

    it('M9: announces calendar module renames, sharing and additions', function () {
        $settings = Livewire::actingAs($this->admin)->test(SectionCalendarSettings::class, ['sectionSlug' => $this->section->slug]);
        $setlist = CalendarModule::create(['portal_section_id' => $this->section->id, 'kind' => 'text', 'name' => 'Setlist', 'sort' => 5]);
        $other = PortalSection::factory()->create(['name' => 'Media']);

        $settings->call('rename', $setlist->id, 'Songs');
        expect($settings->html())->toContain('Saved: Setlist renamed to Songs');

        $settings->call('share', $setlist->id, [$other->id]);
        expect($settings->html())->toContain('Saved: Songs shared with Media');

        $settings->call('share', $setlist->id, []);
        expect($settings->html())->toContain('Saved: Songs is private');

        $settings->call('addModule', 'Notes');
        expect($settings->html())->toContain('Notes added');
    });

    it('M9: says how many entries the Coming up range shows', function () {
        $home = Livewire::actingAs($this->admin)->test(Home::class);

        expect($home->html())->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*1 entry in the next 4 weeks\s*</p>#');

        $home->set('range', 'week');
        expect($home->html())->toMatch('#role="status" aria-live="polite">\s*Nothing coming up this week.\s*</p>#');
    });

    it('M9/m8: announces a short summary of the chosen day, not the whole day view', function () {
        $html = Livewire::actingAs($this->admin)->test(SectionCalendar::class, ['sectionSlug' => $this->section->slug])
            ->set('view', 'month')->call('selectDay', '2026-12-10')->html();

        expect($html)->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*Thursday 10 December, 1 entry\s*</p>#')
            ->not->toContain('<section class="portal-cal__dayview" aria-live="polite">');
    });

    it('M10: ties calendar module errors to their fields', function () {
        $settings = Livewire::actingAs($this->admin)->test(SectionCalendarSettings::class, ['sectionSlug' => $this->section->slug]);
        $setlist = CalendarModule::create(['portal_section_id' => $this->section->id, 'kind' => 'text', 'name' => 'Setlist', 'sort' => 5]);

        $settings->call('addModule', '   ')->assertHasErrors('name');
        expect($settings->html())->toMatch('#id="new-module-name"\s+aria-invalid="true" aria-describedby="new-module-error"#')
            ->toMatch('#<p id="new-module-error" class="portal-cal-settings__error" role="alert">#');

        $settings->call('rename', $setlist->id, '')->assertHasErrors('names.'.$setlist->id);
        expect($settings->html())->toContain('aria-invalid="true" aria-describedby="module-'.$setlist->id.'-error"')
            ->toMatch('#<p id="module-'.$setlist->id.'-error" class="portal-cal-settings__error" role="alert">#');
        expect(CalendarModule::find($setlist->id)->name)->toBe('Setlist');
    });

    it('M10: ties the announcement error to its field', function () {
        $view = (string) file_get_contents(resource_path('views/filament/portal/rota.blade.php'));

        expect($view)->toContain('id="announcement-input"')
            ->toContain('@error(\'announcementDraft\') aria-invalid="true" aria-describedby="announcement-error" @enderror')
            ->toContain('<p id="announcement-error" class="portal-announcement-error" role="alert">');
    });

    it('M11: gives the role, module and picker fields visible labels', function () {
        $grid = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id]);

        expect($grid->html())->toContain('<label for="new-role-name" class="portal-roles__label">Add a role</label>')
            ->toContain('id="new-role-name"')
            ->not->toContain('aria-label="New role name"');

        $grid->call('openPicker', $this->date->id.':'.$this->sound->id);
        expect($grid->html())->toContain('<label for="build-picker-search" class="portal-build__search-label">Search members</label>')
            ->toContain('aria-labelledby="build-picker-purpose build-picker-title"');

        $settings = Livewire::actingAs($this->admin)->test(SectionCalendarSettings::class, ['sectionSlug' => $this->section->slug])->html();
        expect($settings)->toContain('<label for="new-module-name" class="portal-cal-settings__add-label">Add a module</label>')
            ->not->toContain('aria-label="New module name"');
    });

    it('M11: labels the text editor with the module name', function () {
        $setlist = CalendarModule::create(['portal_section_id' => $this->section->id, 'kind' => 'text', 'name' => 'Setlist', 'sort' => 5]);
        $team = CalendarEntry::factory()->create(['date' => '2026-12-12', 'owner_section_id' => $this->section->id]);
        $team->sections()->attach($this->section->id);

        $html = Livewire::actingAs($this->admin)->test(SectionCalendar::class, ['sectionSlug' => $this->section->slug])
            ->call('openEntry', $team->id)->call('editText', $setlist->id)->html();

        expect($html)->toMatch('#class="fi-fo-field-label fi-sr-only".*?Setlist#s');
    });

    it('M13/M14/M17/M18: control borders, past-day text, target sizes and sticky-column scroll padding', function () {
        $css = a11yCss();

        expect($css)->not->toContain('#d1d5db')
            ->not->toMatch('/\.portal-(share-link input|announcement-input|cal-settings__name input|build__panel > input)[^{]*\{[^}]*rgb\(0 0 0 \/ 0\.2\)/')
            ->toMatch('/\.portal-month__chip\s*\{[^}]*border: 1px dashed rgb\(0 0 0 \/ 0\.45\)/')
            ->not->toMatch('/\.portal-month__day\.is-past\s*\{[^}]*opacity/')
            ->not->toMatch('/\.portal-build__table tr\.is-past\s*\{[^}]*opacity/')
            ->not->toMatch('/\.portal-cal__mini-day\.is-past\s*\{[^}]*opacity/')
            ->not->toMatch('/\.portal-minical__day\.is-past\s*\{[^}]*opacity/')
            ->toMatch('/\.portal-build__scroll, \.portal-answers__scroll\s*\{[^}]*scroll-padding-inline-start: 8\.5rem/');

        foreach (['.portal-build__people button.portal-build__remove', '.portal-build__add', '.portal-build__complete', '.portal-tag-input__badge button', '.calendar-module__toggle', '.portal-month__add', '.portal-month__edit'] as $selector) {
            expect($css)->toMatch('/'.preg_quote($selector, '/').'[^{]*\{[^}]*min-height: 1\.5rem/');
        }
    });

    it('M15: sends focus back to the options button and the view switch after the drawer closes or an entry is deleted', function () {
        $team = CalendarEntry::factory()->create(['date' => '2026-12-12', 'owner_section_id' => $this->section->id]);
        $team->sections()->attach($this->section->id);

        $calendar = Livewire::actingAs($this->admin)->test(SectionCalendar::class, ['sectionSlug' => $this->section->slug]);
        expect($calendar->html())->toContain('id="calendar-options-trigger"')
            ->toContain('id="calendar-view-current"')
            ->toContain('x-on:portal-focus.window');

        $calendar->call('openSettings')->call('closeSettings')->assertDispatched('portal-focus', id: 'calendar-options-trigger');
        $calendar->call('openEntry', $team->id)->callAction('deleteTeamEntry')->assertDispatched('portal-focus', id: 'calendar-view-current');
    });

    it('M16: makes the scrolling tables focusable, named regions', function () {
        RotaAssignment::create(['rota_date_id' => $this->date->id, 'person_id' => $this->gina->id, 'rota_role_id' => $this->sound->id]);
        app(RotaPublisher::class)->publish($this->rota, false);

        $build = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->html();
        $published = Livewire::actingAs($this->admin)->withQueryParams(['tab' => 'rota'])->test(RotaPage::class, $this->rotaParams)->html();
        $answers = Livewire::actingAs($this->admin)->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])->call('setView', 'person')->html();

        expect($build)->toContain('<div class="portal-build__scroll" tabindex="0" role="region" aria-label="Rota builder table">')
            ->and($published)->toContain('<div class="portal-rota-table-wrap" tabindex="0" role="region" aria-label="Rota, upcoming dates">')
            ->and($published)->toContain('<th scope="col">Date</th>')
            ->and($answers)->toContain('<div class="portal-answers__scroll" tabindex="0" role="region" aria-label="Availability answers table">');
    });

    it('announces a member\'s availability error once, through the notification only', function () {
        $this->rota->update(['availability_open' => false]);
        $grid = Livewire::actingAs($this->admin)->test(RotaMonthGrid::class, ['rotaId' => $this->rota->id, 'mode' => 'availability']);

        $grid->call('answer', $this->date->id)->assertNotified();

        expect($grid->html())->toMatch('#<p class="sr-only" role="status" aria-live="polite">\s*</p>#');
    });
});
