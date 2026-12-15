<?php

namespace Tests\Feature\Calendar\SectionCalendarAgendaContentTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\SectionCalendar;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->today = PortalTime::today();
});

function aMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user->refresh();
}

function aEntry(array $sections, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create($extra);
    $entry->sections()->attach(array_map(fn ($s) => $s->id, $sections));

    return $entry;
}

function aText(PortalSection $section, string $name, array $sharedWith = [], int $sort = 5): CalendarModule
{
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => $sort]);
    $module->sharedWith()->attach(array_map(fn ($s) => $s->id, $sharedWith));

    return $module;
}

function aWrite(CalendarModule $module, CalendarEntry $entry, string $body): void
{
    CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => $body]);
}

function aAssign(Rota $rota, CalendarEntry $entry, string $role, int $sort, string $name, ?string $note = null, ?Person $person = null): void
{
    RotaPublishedAssignment::create([
        'rota_id' => $rota->id, 'calendar_entry_id' => $entry->id, 'date' => $entry->date->format('Y-m-d'), 'label' => 'x',
        'role_name' => $role, 'role_sort' => $sort, 'person_name' => $name, 'person_id' => $person?->id, 'note' => $note,
    ]);
}

function agenda(User $user, PortalSection $section)
{
    return Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $section->slug]);
}

it('agenda shows my team\'s rota inline with notes', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'starts_at' => '10:30', 'ends_at' => '12:30', 'title' => 'Sunday Service', 'venue' => 'Main hall']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Song Leader', 1, 'Jane Doe');
    aAssign($rota, $sunday, 'Acoustic G', 2, 'James Lee', 'support back up');

    agenda($member, $this->music)
        ->assertSeeInOrder(['10:30–12:30', 'Sunday Service', 'Main hall', 'Rota', 'Song Leader', 'Jane Doe', 'Acoustic G', 'James Lee', 'support back up'])
        ->assertSeeHtml('>JD</span>')
        ->assertSeeHtml('>JL</span>')
        ->assertSee('· support back up');
});

it('agenda shows a shared setlist inline under its module name', function () {
    $member = aMember($this->media);
    $sunday = aEntry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $own = aText($this->media, 'Camera plan');
    $setlist = aText($this->music, 'Setlist', [$this->media], 1);
    aWrite($setlist, $sunday, '<p>Revival – original key</p>');
    aWrite($own, $sunday, '<p>Wide shot</p>');

    agenda($member, $this->media)
        ->assertSeeInOrder(['Sunday Service', 'Camera plan', 'Wide shot', 'Setlist', 'Revival – original key'])
        ->assertDontSee('Shared by');
});

it('agenda never shows another team\'s private module', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    aWrite(aText($this->media, 'Media private'), $sunday, '<p>Secret plan</p>');
    $mediaRota = Rota::factory()->published()->create(['portal_section_id' => $this->media->id]);
    aAssign($mediaRota, $sunday, 'Camera', 1, 'Hidden Hal');

    agenda($member, $this->music)
        ->assertSee('Sunday Service')
        ->assertDontSee('Media private')
        ->assertDontSee('Secret plan')
        ->assertDontSee('Hidden Hal');
});

it('agenda shows no team badges or module markers', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    aWrite(aText($this->music, 'Setlist'), $sunday, '<p>Songs</p>');

    agenda($member, $this->music)
        ->assertSee('Sunday Service')
        ->assertDontSeeHtml('portal-cal__badge')
        ->assertDontSeeHtml('portal-cal__marker')
        ->assertDontSee('Media');
});

it('the viewer\'s own name is highlighted', function () {
    $member = aMember($this->music);
    $other = Person::create(['first_name' => 'Jane', 'last_name' => 'Doe']);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Vocals', 1, 'Jane Doe', null, $other);
    aAssign($rota, $sunday, 'Bass', 2, $member->person->name, 'late', $member->person);

    expect(substr_count(agenda($member, $this->music)->html(), 'portal-person is-me'))->toBe(1);

    agenda($member, $this->music)
        ->assertSeeHtml('portal-person is-me')
        ->assertSeeHtml('<span class="portal-person__name">'.e($member->person->name).'</span>');
});

it('an entry with nothing shows one compact line', function () {
    $member = aMember($this->music);
    aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Band rehearsal']);
    CalendarEntry::factory()->holiday()->create(['date' => $this->today->addDays(4)->format('Y-m-d'), 'title' => 'Bank holiday']);

    $html = agenda($member, $this->music)->html();

    expect(substr_count($html, '(nothing added yet)'))->toBe(1)
        ->and($html)->toContain('Bank holiday')
        ->and($html)->toContain('(holiday)');
});

it('agenda query count does not grow with entries', function () {
    $member = aMember($this->music);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    $setlist = aText($this->music, 'Setlist');
    $shared = aText($this->media, 'Camera plan', [$this->music]);
    $make = function (int $from, int $to) use ($rota, $setlist, $shared): void {
        foreach (range($from, $to) as $i) {
            $entry = aEntry([$this->music, $this->media], ['date' => $this->today->addDays($i)->format('Y-m-d'), 'title' => "Event $i"]);
            aWrite($setlist, $entry, "<p>Song $i</p>");
            aWrite($shared, $entry, "<p>Shot $i</p>");
            aAssign($rota, $entry, 'Vocals', 1, "Singer $i", null, Person::create(['first_name' => 'Singer', 'last_name' => (string) $i]));
        }
    };
    $count = function () use ($member): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        agenda($member, $this->music)->assertSee('Event 1');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $make(1, 3);
    $count();
    $few = $count();
    $make(4, 10);

    expect($count())->toBe($few);
});

it('text in the agenda is sanitised and clamped with show more', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $setlist = aText($this->music, 'Setlist');
    DB::table('calendar_texts')->insert([
        'calendar_module_id' => $setlist->id, 'calendar_entry_id' => $sunday->id,
        'body' => '<p>Key <a href="javascript:alert(1)">bad</a> <a href="https://chords.test/x">chords</a><script>alert(2)</script><img src=x onerror=alert(3)></p>',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    agenda($member, $this->music)
        ->assertSeeHtml('<a href="https://chords.test/x" target="_blank" rel="noopener noreferrer">chords</a>')
        ->assertDontSeeHtml('javascript:')
        ->assertDontSeeHtml('<script>alert(2)')
        ->assertDontSeeHtml('onerror')
        ->assertSee('Show more');
});

it('clicking an entry card still opens the pop-up', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);

    agenda($member, $this->music)
        ->assertSeeHtml('wire:click="openEntry('.$sunday->id.')"')
        ->call('openEntry', $sunday->id)
        ->assertSet('openEntryId', $sunday->id);
});

it('month view chips show venue, the viewer\'s roles and a text preview', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music, $this->media], ['date' => $this->today->format('Y-m-d'), 'starts_at' => '10:30', 'title' => 'Sunday Service', 'venue' => 'Main hall']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Bass', 1, $member->person->name, null, $member->person);
    aAssign($rota, $sunday, 'Vocals', 2, 'Jane Doe');
    aWrite(aText($this->music, 'Setlist'), $sunday, '<p><strong>Revival</strong> – original key</p><p>'.str_repeat('More songs ', 20).'</p>');
    aWrite(aText($this->media, 'Media private'), $sunday, '<p>Secret plan</p>');

    $full = agenda($member, $this->music)->set('view', 'month')->html();
    $html = substr($full, 0, strpos($full, 'portal-cal__mini'));

    expect($html)->toContain('portal-month__venue')
        ->toContain('Main hall')
        ->toContain('portal-month__you is-me')
        ->toContain('You: Bass')
        ->toContain('Revival – original key')
        ->not->toContain('<strong>Revival')
        ->not->toContain('Secret plan')
        ->not->toContain('Jane Doe')
        ->not->toContain('portal-cal__badge')
        ->toContain('wire:click="openEntry('.$sunday->id.')"');
});

it('month view has no highlighted line when the viewer is not on the rota', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Vocals', 1, 'Jane Doe');

    expect(agenda($member, $this->music)->set('view', 'month')->html())->not->toContain('portal-month__you');
});

it('month view shows several roles with notes', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Bass', 1, $member->person->name, null, $member->person);
    aAssign($rota, $sunday, 'Vocals', 2, $member->person->name, 'harmony', $member->person);

    agenda($member, $this->music)->set('view', 'month')->assertSee('You: Bass, Vocals (harmony)');
});

it('month view query count does not grow with entries', function () {
    $member = aMember($this->music);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    $setlist = aText($this->music, 'Setlist');
    $first = $this->today->startOfMonth();
    $make = function (int $from, int $to) use ($rota, $setlist, $member, $first): void {
        foreach (range($from, $to) as $i) {
            $entry = aEntry([$this->music], ['date' => $first->addDays($i % 28)->format('Y-m-d'), 'title' => "Event $i"]);
            aWrite($setlist, $entry, "<p>Song $i</p>");
            aAssign($rota, $entry, 'Bass', 1, $member->person->name, null, $member->person);
        }
    };
    $component = agenda($member, $this->music)->set('view', 'month');
    $count = function () use ($component): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->call('$refresh');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $make(1, 3);
    $count();
    $few = $count();
    $make(4, 12);

    expect($count())->toBe($few);
});

it('agenda puts rota and other content in separate columns', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Vocals', 1, 'Jane Doe');
    aWrite(aText($this->music, 'Setlist'), $sunday, '<p>Revival</p>');

    $html = agenda($member, $this->music)->html();

    expect(substr_count($html, 'portal-cal__col--rota'))->toBe(1)
        ->and(substr_count($html, 'portal-cal__col--info'))->toBe(1);

    agenda($member, $this->music)
        ->assertSeeHtmlInOrder(['portal-cal__col--rota', 'Vocals', 'portal-cal__col--info', 'Setlist', 'Revival']);
});

it('agenda text-only entry has no rota column', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    aWrite(aText($this->music, 'Setlist'), $sunday, '<p>Revival</p>');

    agenda($member, $this->music)
        ->assertSeeHtml('portal-cal__col--info')
        ->assertDontSeeHtml('portal-cal__col--rota');
});

it('agenda rota-only entry has no info column', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Vocals', 1, 'Jane Doe');

    agenda($member, $this->music)
        ->assertSeeHtml('portal-cal__col--rota')
        ->assertDontSeeHtml('portal-cal__col--info');
});

it('agenda groups entries under one month heading per month, in order, across load more', function () {
    $member = aMember($this->music);
    foreach (range(1, 55) as $i) {
        aEntry([$this->music], ['date' => $this->today->addDays($i)->format('Y-m-d'), 'title' => sprintf('Event %02d', $i)]);
    }
    $months = collect(range(1, 55))->map(fn ($i) => $this->today->addDays($i)->format('F Y'))->unique()->values()->all();
    $shownMonths = collect(range(1, 50))->map(fn ($i) => $this->today->addDays($i)->format('F Y'))->unique()->values()->all();
    $headings = fn (string $html): array => preg_match_all('/<h3 class="portal-cal__month"[^>]*>\s*([^<]+?)\s*<\/h3>/', $html, $m) ? $m[1] : [];

    $component = agenda($member, $this->music);
    expect($headings($component->html()))->toBe($shownMonths);

    $component->call('loadMore');
    expect($headings($component->html()))->toBe($months);
});

it('agenda rota lines put the role and the people in separate stackable parts', function () {
    $member = aMember($this->music);
    $sunday = aEntry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Vocals', 1, 'Jane Doe');

    agenda($member, $this->music)
        ->assertSeeHtmlInOrder(['portal-rota-line', 'calendar-module__role', 'Vocals', 'portal-rota-line__people', 'Jane Doe']);
});

function miniMonth(): CarbonImmutable
{
    return PortalTime::today()->startOfMonth()->addMonthsNoOverflow(2);
}

function miniView(User $user, PortalSection $section)
{
    return agenda($user, $section)->set('view', 'month')->call('nextMonth')->call('nextMonth');
}

/** The part of the month view that lists the selected day's entries. */
function dayView(string $html): string
{
    $start = strpos($html, 'portal-cal__dayview');
    expect($start)->not->toBeFalse();

    return substr($html, $start);
}

it('month view has a mobile mini calendar with day buttons, dots and spoken labels', function () {
    $member = aMember($this->music);
    $first = miniMonth();
    $fourth = $first->addDays(3);
    $sunday = aEntry([$this->music], ['date' => $fourth->format('Y-m-d'), 'title' => 'Sunday Service']);
    aEntry([$this->music], ['date' => $fourth->format('Y-m-d'), 'title' => 'Evening prayer']);
    foreach (range(1, 5) as $i) {
        aEntry([$this->music], ['date' => $first->addDays(9)->format('Y-m-d'), 'title' => "Busy $i"]);
    }
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);
    aAssign($rota, $sunday, 'Bass', 1, $member->person->name, null, $member->person);

    $html = miniView($member, $this->music)->html();
    $mini = substr($html, strpos($html, 'portal-cal__mini'));

    expect($html)->toContain('portal-cal__mini')
        ->and($html)->toContain('portal-month__chip--detail')
        ->and($mini)->toContain('wire:click="selectDay(\''.$fourth->format('Y-m-d').'\')"')
        ->and($mini)->toContain('aria-label="'.$fourth->format('l j F').', 2 entries, you&#039;re on the rota"')
        ->and($mini)->toContain('aria-label="'.$first->addDays(9)->format('l j F').', 5 entries"')
        ->and($mini)->toContain('aria-label="'.$first->format('l j F').', no entries"')
        ->and(substr_count($mini, 'portal-cal__dot is-me'))->toBe(1)
        ->and(preg_match_all('/class="portal-cal__dot[" ]/', $mini))->toBe(5)
        ->and($mini)->toContain('+2');
});

it('month view selects the first day with entries and lists them as agenda cards', function () {
    $member = aMember($this->music);
    $first = miniMonth();
    aEntry([$this->music], ['date' => $first->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service', 'venue' => 'Main hall']);
    aEntry([$this->music], ['date' => $first->addDays(9)->format('Y-m-d'), 'title' => 'Band rehearsal']);

    $component = miniView($member, $this->music);
    $html = $component->html();

    expect(dayView($html))->toContain('Sunday Service')
        ->and(dayView($html))->toContain('portal-cal__card')
        ->and(dayView($html))->toContain('Main hall')
        ->and(dayView($html))->not->toContain('Band rehearsal')
        ->and($html)->toMatch('/aria-label="'.preg_quote($first->addDays(3)->format('l j F'), '/').', 1 entry"\s+aria-pressed="true"/');

    $component->call('selectDay', $first->addDays(9)->format('Y-m-d'))
        ->assertSet('selectedDay', $first->addDays(9)->format('Y-m-d'));
    $html = $component->html();

    expect(dayView($html))->toContain('Band rehearsal')
        ->and(dayView($html))->not->toContain('Sunday Service')
        ->and($html)->toMatch('/aria-label="'.preg_quote($first->addDays(9)->format('l j F'), '/').', 1 entry"\s+aria-pressed="true"/');

    $component->call('selectDay', $first->addDays(5)->format('Y-m-d'));
    expect(dayView($component->html()))->toContain('Nothing on this day.');

    $component->call('selectDay', $first->addMonthsNoOverflow(1)->format('Y-m-d'))
        ->assertSet('selectedDay', $first->addDays(5)->format('Y-m-d'))
        ->call('selectDay', 'not-a-date')
        ->assertSet('selectedDay', $first->addDays(5)->format('Y-m-d'));
});

it('month view selects today when today has entries', function () {
    $member = aMember($this->music);
    aEntry([$this->music], ['date' => $this->today->startOfMonth()->format('Y-m-d'), 'title' => 'Earlier thing']);
    aEntry([$this->music], ['date' => $this->today->format('Y-m-d'), 'title' => 'Today thing']);

    $html = agenda($member, $this->music)->set('view', 'month')->html();

    expect(dayView($html))->toContain('Today thing');
    if (! $this->today->isSameDay($this->today->startOfMonth())) {
        expect(dayView($html))->not->toContain('Earlier thing');
    }
});

it('month view resets the selected day when the month changes', function () {
    $member = aMember($this->music);
    $first = miniMonth();
    aEntry([$this->music], ['date' => $first->addDays(3)->format('Y-m-d'), 'title' => 'This month']);
    aEntry([$this->music], ['date' => $first->addMonthsNoOverflow(1)->addDays(6)->format('Y-m-d'), 'title' => 'Next month']);

    $component = miniView($member, $this->music)->call('selectDay', $first->addDays(3)->format('Y-m-d'))
        ->call('nextMonth')
        ->assertSet('selectedDay', null);

    expect(dayView($component->html()))->toContain('Next month');
});
