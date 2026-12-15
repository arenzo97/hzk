<?php

namespace Tests\Feature\Calendar\HomeComingUpTest;

use App\Filament\Portal\Pages\Home;
use App\Filament\Portal\Pages\SectionPage;
use App\Livewire\Portal\SectionCalendar;
use App\Models\CalendarEntry;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->other = PortalSection::factory()->create(['name' => 'Kitchen', 'sort' => 3]);
    $this->today = PortalTime::today();
});

function member(PortalSection ...$sections): User
{
    $user = User::factory()->create();

    foreach ($sections as $section) {
        Members::add($section, $user);
    }

    return $user->refresh();
}

function entry(array $sections, int $inDays, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create(['date' => PortalTime::today()->addDays($inDays)->format('Y-m-d')] + $extra);
    $entry->sections()->attach(array_map(fn ($s) => $s->id, $sections));

    return $entry;
}

function assign(Rota $rota, CalendarEntry $entry, string $role, ?Person $person, ?string $note = null): void
{
    RotaPublishedAssignment::create([
        'rota_id' => $rota->id, 'calendar_entry_id' => $entry->id, 'date' => $entry->date->format('Y-m-d'), 'label' => 'x',
        'role_name' => $role, 'role_sort' => 1, 'person_name' => $person?->name ?? 'Someone', 'person_id' => $person?->id, 'note' => $note,
    ]);
}

function home(User $user)
{
    return Livewire::actingAs($user)->test(Home::class);
}

it('merges entries from my member sections in date order, once each', function () {
    $user = member($this->music, $this->media);
    entry([$this->media], 5, ['title' => 'Media Training', 'starts_at' => '19:00', 'ends_at' => '21:00', 'venue' => 'Room 2']);
    entry([$this->music], 2, ['title' => 'Band Practice']);
    entry([$this->music, $this->media], 9, ['title' => 'Joint Service']);

    $page = home($user)
        ->assertSee('Coming up')
        ->assertSeeInOrder(['Coming up', 'Band Practice', '19:00–21:00', 'Media Training', 'Room 2', 'Joint Service', 'Music']);

    expect(substr_count($page->html(), 'Joint Service'))->toBe(1)
        ->and($page->html())->toContain($this->today->addDays(2)->format('D j M'));
});

it('leaves out sections I am not a member of, even with ViewAll', function () {
    $user = member($this->music);
    $user->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));
    entry([$this->music], 2, ['title' => 'Band Practice']);
    entry([$this->other], 3, ['title' => 'Kitchen Rota Day']);

    home($user)->assertSee('Band Practice')->assertDontSee('Kitchen Rota Day');
});

it('leaves out past entries and those beyond four weeks, and shows at most 8', function () {
    $user = member($this->music);
    entry([$this->music], -1, ['title' => 'Yesterday Thing']);
    entry([$this->music], 29, ['title' => 'Far Future Thing']);
    entry([$this->music], 28, ['title' => 'Edge Thing']);

    foreach (range(1, 9) as $i) {
        entry([$this->music], $i, ['title' => "Upcoming {$i}x"]);
    }

    home($user)
        ->assertDontSee('Yesterday Thing')->assertDontSee('Far Future Thing')->assertDontSee('Edge Thing')
        ->assertSee('Upcoming 8x')->assertDontSee('Upcoming 9x');
});

it('includes edge day 28 when there is room', function () {
    $user = member($this->music);
    entry([$this->music], 28, ['title' => 'Edge Thing']);

    home($user)->assertSee('Edge Thing');
});

it('shows my roles from a published rota only', function () {
    $user = member($this->music);
    $person = $user->person;
    $sunday = entry([$this->music], 3, ['title' => 'Sunday Service']);
    $monday = entry([$this->music], 4, ['title' => 'Monday Prayer']);
    assign(Rota::factory()->published()->create(['portal_section_id' => $this->music->id]), $sunday, 'Bass', $person, 'bring amp');
    assign(Rota::factory()->create(['portal_section_id' => $this->music->id]), $monday, 'Drums', $person);

    home($user)
        ->assertSeeHtml('portal-month__you is-me')
        ->assertSee('You: Bass (bring amp)')
        ->assertDontSee('You: Drums');
});

it('shows holidays as a compact line', function () {
    $user = member($this->music);
    CalendarEntry::factory()->holiday()->create(['date' => $this->today->addDays(6)->format('Y-m-d'), 'title' => 'Boxing Day']);

    home($user)->assertSee('Boxing Day')->assertSeeHtml('portal-upcoming__holiday');
});

it('links each entry to its section calendar with the entry open, first section by sort', function () {
    $user = member($this->music, $this->media);
    $joint = entry([$this->media, $this->music], 3, ['title' => 'Joint Service']);

    $url = SectionPage::getUrl(['slug' => $this->music->slug, 'tab' => 'calendar', 'entry' => $joint->id]);

    home($user)->assertSeeHtml('href="'.e($url).'"')
        ->assertSeeHtml('href="'.e(SectionPage::getUrl(['slug' => $this->media->slug, 'tab' => 'calendar', 'entry' => $joint->id])).'"');
});

it('says when nothing is coming up', function () {
    home(member($this->music))->assertSee('Coming up')->assertSee('Nothing coming up in the next 4 weeks.');
});

it('hides the card without member sections', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));
    entry([$this->music], 2, ['title' => 'Band Practice']);

    home($user)->assertDontSee('Coming up')->assertDontSee('Band Practice');
});

it('ignores inactive member sections', function () {
    $user = member($this->music);
    $this->music->update(['is_active' => false]);
    entry([$this->music], 2, ['title' => 'Band Practice']);

    home($user)->assertDontSee('Coming up')->assertDontSee('Band Practice');
});

it('runs the same number of queries for 3 and 8 entries', function () {
    $user = member($this->music, $this->media);
    $rota = Rota::factory()->published()->create(['portal_section_id' => $this->music->id]);

    $count = function () use ($user): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        home($user);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    foreach (range(1, 3) as $i) {
        assign($rota, entry([$this->music, $this->media], $i), 'Bass', $user->person);
    }
    home($user);
    $three = $count();

    foreach (range(4, 8) as $i) {
        assign($rota, entry([$this->music, $this->media], $i), 'Bass', $user->person);
    }

    expect($count())->toBe($three);
});

it('opens the linked entry on the section calendar', function () {
    $user = member($this->music);
    $mine = entry([$this->music], 3, ['title' => 'Band Practice']);

    Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $this->music->slug, 'entry' => $mine->id])
        ->assertSet('openEntryId', $mine->id);

    Livewire::actingAs($user)->withQueryParams(['tab' => 'calendar', 'entry' => $mine->id])
        ->test(SectionPage::class, ['slug' => $this->music->slug])
        ->assertSet('tab', 'calendar')
        ->assertSeeHtml('portal-cal__modal');
});

it('ignores a deep-linked entry from another section', function () {
    $user = member($this->music);
    $theirs = entry([$this->other], 3, ['title' => 'Kitchen Rota Day']);

    Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $this->music->slug, 'entry' => $theirs->id])
        ->assertOk()->assertSet('openEntryId', null)->assertDontSee('Kitchen Rota Day');

    Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $this->music->slug, 'entry' => 999999])
        ->assertOk()->assertSet('openEntryId', null);
});

it('defaults to four weeks', function () {
    home(member($this->music))->assertSet('range', '4w')->assertSeeHtml('aria-pressed="true"');
});

it('stops the week range at this week\'s Sunday', function () {
    $user = member($this->music);
    $toSunday = $this->today->endOfWeek()->diffInDays($this->today, true);
    entry([$this->music], (int) $toSunday, ['title' => 'Sunday Thing']);
    entry([$this->music], (int) $toSunday + 1, ['title' => 'Monday Thing']);

    home($user)->set('range', 'week')->assertSee('Sunday Thing')->assertDontSee('Monday Thing');
});

it('includes day 56 and excludes day 57 on eight weeks', function () {
    $user = member($this->music);
    entry([$this->music], 56, ['title' => 'Day Fifty Six']);
    entry([$this->music], 57, ['title' => 'Day Fifty Seven']);

    home($user)->set('range', '8w')->assertSee('Day Fifty Six')->assertDontSee('Day Fifty Seven');
    home($user)->assertDontSee('Day Fifty Six');
});

it('falls back to four weeks for an invalid range', function () {
    Livewire::actingAs(member($this->music))->withQueryParams(['upcoming' => 'bogus'])->test(Home::class)->assertSet('range', '4w');
    Livewire::actingAs(member($this->music))->withQueryParams(['upcoming' => '8w'])->test(Home::class)->assertSet('range', '8w');
});

it('shows more eight at a time and resets when the range changes', function () {
    $user = member($this->music);

    foreach (range(1, 20) as $i) {
        entry([$this->music], $i, ['title' => "Item {$i}x"]);
    }

    home($user)
        ->assertSee('Item 8x')->assertDontSee('Item 9x')->assertSee('Show more')
        ->call('showMore')->assertSee('Item 16x')->assertDontSee('Item 17x')->assertSee('Show more')
        ->call('showMore')->assertSee('Item 20x')->assertDontSee('Show more')
        ->set('range', 'week')->assertSet('shown', 8)
        ->set('range', '4w')->assertDontSee('Item 9x');
});

it('says nothing is coming up for each range', function () {
    $page = home(member($this->music));
    $page->set('range', 'week')->assertSee('Nothing coming up this week.')
        ->set('range', '4w')->assertSee('Nothing coming up in the next 4 weeks.')
        ->set('range', '8w')->assertSee('Nothing coming up in the next 8 weeks.');
});
