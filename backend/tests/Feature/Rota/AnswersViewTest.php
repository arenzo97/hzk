<?php

namespace Tests\Feature\Rota\AnswersViewTest;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\RotaPage;
use App\Livewire\Portal\RotaAvailabilityTable;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Members;

/*
 * The managers' answers table: "By date" (the default, counts per date with names on demand) and
 * "By person" (a filtered people x dates grid for one month in a contained scroll box).
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    Filament::setCurrentPanel('portal');
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['availability_open' => true]);

    $this->admin = User::factory()->create();
    Members::add($this->section, $this->admin, PortalRole::Admin)->update(['first_name' => 'Zara', 'last_name' => 'Admin']);
    $this->ada = Members::add($this->section, Person::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), tags: ['keys']);
    $this->bob = Members::add($this->section, Person::factory()->create(['first_name' => 'Bob', 'last_name' => 'Brown']), tags: ['vocals']);
    $this->cy = Members::add($this->section, Person::factory()->create(['first_name' => 'Cy', 'last_name' => 'Cole']), tags: ['keys', 'vocals']);

    $this->past = RotaDate::factory()->for($this->rota)->on('2026-11-22', 'Old service')->create();
    $this->dec6 = RotaDate::factory()->for($this->rota)->on('2026-12-06', 'Morning')->create();
    $this->dec13 = RotaDate::factory()->for($this->rota)->on('2026-12-13', 'Carol service')->create();
    $this->jan3 = RotaDate::factory()->for($this->rota)->on('2027-01-03', 'New year')->create();

    $answer = fn (RotaDate $d, Person $p, AvailabilityStatus $s) => Answer::create(['rota_date_id' => $d->id, 'person_id' => $p->id, 'status' => $s]);
    $answer($this->dec6, $this->ada, AvailabilityStatus::Available);
    $answer($this->dec6, $this->bob, AvailabilityStatus::Unavailable);
    $answer($this->dec13, $this->cy, AvailabilityStatus::Unavailable);
    $answer($this->jan3, $this->ada, AvailabilityStatus::Unavailable);
    $answer($this->past, $this->bob, AvailabilityStatus::Available);
});

afterEach(fn () => Carbon::setTestNow());

function answersTable(object $test, array $query = [])
{
    return Livewire::actingAs($test->admin)->withQueryParams($query)->test(RotaAvailabilityTable::class, ['rotaId' => $test->rota->id]);
}

function countsFor(string $html, RotaDate $date): string
{
    preg_match('#id="answers-date-'.$date->id.'".*?<p class="portal-answers__counts">(.*?)</p>#s', $html, $m);

    return trim((string) preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? '')));
}

/** The names listed under one answer group heading, e.g. "Unavailable (1)". */
function namesIn(string $html, string $heading): array
{
    preg_match('#<h5 class="portal-answers__group-title">'.preg_quote($heading, '#').'</h5>\s*<ul[^>]*>(.*?)</ul>#s', $html, $m);
    preg_match_all('#<span class="portal-person__name">(.*?)</span>#', $m[1] ?? '', $names);

    return $names[1];
}

it('shows answers by date by default with counts per upcoming date', function () {
    $table = answersTable($this);
    $html = $table->html();

    expect($table->get('view'))->toBe('date')
        ->and($html)->toContain('aria-pressed="true">By date</button>')
        ->and($html)->toContain('aria-pressed="false">By person</button>')
        ->and(countsFor($html, $this->dec6))->toBe('✓ 1 available · ✗ 1 unavailable · – 2 no answer')
        ->and(countsFor($html, $this->dec13))->toBe('✓ 0 available · ✗ 1 unavailable · – 3 no answer')
        ->and(countsFor($html, $this->jan3))->toBe('✓ 0 available · ✗ 1 unavailable · – 3 no answer')
        ->and($html)->toContain('Morning')
        ->and($html)->not->toContain('id="answers-date-'.$this->past->id.'"')
        ->and($html)->not->toContain('Ada Lovelace');
});

it('shows past dates when asked', function () {
    $html = answersTable($this)->set('showPast', true)->html();

    expect(countsFor($html, $this->past))->toBe('✓ 1 available · ✗ 0 unavailable · – 3 no answer');
});

it('words the counts for an unavailable-only rota', function () {
    $this->rota->update(['availability_mode' => AvailabilityMode::UnavailableOnly]);

    $html = answersTable($this)->html();

    expect(countsFor($html, $this->dec6))->toBe('✗ 1 unavailable · 3 assumed available')
        ->and($html)->not->toContain('no answer');
});

it('expands a date to list names grouped by answer', function () {
    $table = answersTable($this);
    expect($table->html())->toContain('aria-expanded="false" aria-controls="answers-names-'.$this->dec6->id.'"');

    $html = $table->call('toggleDate', $this->dec6->id)->html();

    expect($html)->toContain('aria-expanded="true" aria-controls="answers-names-'.$this->dec6->id.'"')
        ->and(namesIn($html, 'Available (1)'))->toBe(['Ada Lovelace'])
        ->and(namesIn($html, 'Unavailable (1)'))->toBe(['Bob Brown'])
        ->and(namesIn($html, 'No answer (2)'))->toBe(['Cy Cole', 'Zara Admin']);

    expect($table->call('toggleDate', $this->dec6->id)->html())->not->toContain('Ada Lovelace');
});

it('groups names as unavailable and assumed available on an unavailable-only rota', function () {
    $this->rota->update(['availability_mode' => AvailabilityMode::UnavailableOnly]);

    $html = answersTable($this)->call('toggleDate', $this->dec6->id)->html();

    expect(namesIn($html, 'Unavailable (1)'))->toBe(['Bob Brown'])
        ->and(namesIn($html, 'Assumed available (3)'))->toBe(['Ada Lovelace', 'Cy Cole', 'Zara Admin'])
        ->and($html)->not->toContain('No answer (');
});

it('ignores an unknown date when expanding', function () {
    $other = RotaDate::factory()->create();

    $html = answersTable($this)->call('toggleDate', $other->id)->html();

    expect($html)->not->toContain('answers-names-'.$other->id.'"');
});

it('persists the view choice in the answers URL parameter', function () {
    $html = answersTable($this, ['answers' => 'person'])->html();

    expect($html)->toContain('aria-pressed="true">By person</button>')
        ->and($html)->toContain('<div class="portal-answers__scroll" tabindex="0" role="region" aria-label="Availability answers table">');

    answersTable($this)->call('setView', 'person')->assertSet('view', 'person');
    answersTable($this)->call('setView', 'nonsense')->assertSet('view', 'date');
    expect(answersTable($this, ['answers' => 'nonsense'])->html())->toContain('aria-pressed="true">By date</button>');
});

it('shows people as rows with compact cells and an accessible name per cell', function () {
    $html = answersTable($this, ['answers' => 'person'])->html();

    expect($html)->toContain('<th scope="row">Ada Lovelace</th>')
        ->and($html)->toMatch('#<td class="is-yes"><span aria-hidden="true">✓</span><span class="sr-only">Ada Lovelace: Sunday 6 December, Morning, Available</span></td>#')
        ->and($html)->toMatch('#<td class="is-no"><span aria-hidden="true">✗</span><span class="sr-only">Bob Brown: Sunday 6 December, Morning, Unavailable</span></td>#')
        ->and($html)->toMatch('#<td class=""><span aria-hidden="true">–</span><span class="sr-only">Cy Cole: Sunday 6 December, Morning, No answer</span></td>#');
});

it('narrows the people by name search and by tag', function () {
    $table = answersTable($this, ['answers' => 'person']);

    $html = $table->set('search', 'lOVE')->html();
    expect($html)->toContain('<th scope="row">Ada Lovelace</th>')
        ->and($html)->not->toContain('<th scope="row">Bob Brown</th>')
        ->and($html)->toContain('1 person shown');

    $html = $table->set('search', '')->set('tag', 'vocals')->html();
    expect($html)->toContain('<th scope="row">Bob Brown</th>')
        ->and($html)->toContain('<th scope="row">Cy Cole</th>')
        ->and($html)->not->toContain('<th scope="row">Ada Lovelace</th>')
        ->and($html)->toContain('<option value="keys"')
        ->and($html)->toContain('2 people shown');

    expect($table->set('search', 'nobody')->html())->toContain('No one matches');
});

it('shows one month of dates at a time when the rota spans months', function () {
    $table = answersTable($this, ['answers' => 'person']);
    $html = $table->html();

    expect($html)->toContain('id="answers-month"')
        ->and($html)->toContain('<option value="2027-01"')
        ->and($html)->toContain('<option value="2026-11"')
        ->and($table->get('month'))->toBe('2026-12')
        ->and($html)->toContain('Sun 6 Dec')
        ->and($html)->not->toContain('Sun 3 Jan');

    $html = $table->set('month', '2027-01')->html();
    expect($html)->toContain('Sun 3 Jan')->and($html)->not->toContain('Sun 6 Dec');
});

it('hides the month selector when the dates fit in one month', function () {
    $this->past->delete();
    $this->jan3->delete();

    expect(answersTable($this, ['answers' => 'person'])->html())->not->toContain('id="answers-month"');
});

it('loads the answers in a fixed number of queries however many people and dates', function (string $view) {
    $count = function () use ($view): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        answersTable($this, ['answers' => $view])->call('toggleDate', $this->dec6->id)->call('toggleDate', $this->dec13->id);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $count(); // warms the permission cache
    $before = $count();
    foreach (range(1, 6) as $i) {
        $p = Members::add($this->section, Person::factory()->create());
        Answer::create(['rota_date_id' => $this->dec13->id, 'person_id' => $p->id, 'status' => AvailabilityStatus::Unavailable]);
    }
    RotaDate::factory()->for($this->rota)->on('2026-12-20', 'Extra')->create();

    expect($count())->toBe($before);
})->with(['date', 'person']);

it('keeps the answers grid and the build grid in contained scroll boxes with sticky headers', function () {
    $answers = answersTable($this, ['answers' => 'person'])->html();
    $build = Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])->html();
    $css = (string) file_get_contents(public_path('css/portal.css'));

    expect($answers)->toContain('class="portal-answers__scroll"')
        ->and($build)->toContain('class="portal-build__scroll"')
        ->and($css)->toMatch('/\.portal-build__scroll, \.portal-answers__scroll\s*\{[^}]*overflow: auto;[^}]*max-height: 70vh;[^}]*contain: inline-size/')
        ->and($css)->toMatch('/\.portal-build__table thead th, \.portal-answers__table thead th\s*\{[^}]*position: sticky;[^}]*top: 0/');
});

it('refuses the answers table to a non-manager', function () {
    $member = User::factory()->create();
    Members::add($this->section, $member);

    Livewire::actingAs($member)->test(RotaAvailabilityTable::class, ['rotaId' => $this->rota->id])->assertForbidden();

    $this->actingAs($member)->get(RotaPage::urlFor($this->section, $this->rota).'?tab=availability')
        ->assertOk()
        ->assertDontSee('By person');
});
