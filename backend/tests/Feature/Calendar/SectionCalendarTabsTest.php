<?php

namespace Tests\Feature\Calendar\SectionCalendarTabsTest;

use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionPage;
use App\Livewire\Portal\SectionCalendar;
use App\Livewire\Portal\SectionCalendarSettings;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->today = PortalTime::today();
});

function person(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function entry(array $sections, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create($extra);
    $entry->sections()->attach(array_map(fn ($s) => $s->id, $sections));

    return $entry;
}

function textModule(PortalSection $section, string $name, array $sharedWith = []): CalendarModule
{
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => 5]);
    $module->sharedWith()->attach(array_map(fn ($s) => $s->id, $sharedWith));

    return $module;
}

function calendar(User $user, PortalSection $section)
{
    return Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $section->slug]);
}

function settings(User $user, PortalSection $section)
{
    return Livewire::actingAs($user)->test(SectionCalendarSettings::class, ['sectionSlug' => $section->slug]);
}

it('the section shows Calendar instead of Rotas', function () {
    $member = person($this->music);

    $page = Livewire::actingAs($member)->test(SectionPage::class, ['slug' => $this->music->slug]);

    expect($page->instance()->tabs())->toBe(['calendar' => 'Calendar']);
    $page->assertSet('tab', 'calendar')->assertSeeLivewire(SectionCalendar::class);
});

it('has no Calendar settings tab; the old url falls back to the calendar and opens the panel for managers', function () {
    $admin = person($this->music, PortalRole::Admin);
    $member = person($this->music);

    $page = Livewire::actingAs($admin)->test(SectionPage::class, ['slug' => $this->music->slug]);
    expect($page->instance()->tabs())->toBe(['calendar' => 'Calendar']);
    $page->call('selectTab', 'calendar-settings')->assertSet('tab', 'calendar');

    Livewire::actingAs($admin)->withQueryParams(['tab' => 'calendar-settings'])->test(SectionPage::class, ['slug' => $this->music->slug])
        ->assertSet('tab', 'calendar')->assertSeeLivewire(SectionCalendarSettings::class);

    Livewire::actingAs($member)->withQueryParams(['tab' => 'calendar-settings'])->test(SectionPage::class, ['slug' => $this->music->slug])
        ->assertSet('tab', 'calendar')->assertDontSeeLivewire(SectionCalendarSettings::class);

    settings($member, $this->music)->assertForbidden();
});

it('the toolbar has a more-options menu with Calendar settings, for managers only', function () {
    $admin = person($this->music, PortalRole::Admin);
    $member = person($this->music);
    $allMembers = User::factory()->create();
    Permission::findOrCreate('ManageAllMembers:PortalSection');
    $allMembers->givePermissionTo('ManageAllMembers:PortalSection');
    Permission::findOrCreate('ViewAll:PortalSection');
    $allMembers->givePermissionTo('ViewAll:PortalSection');

    foreach ([$admin, $allMembers] as $manager) {
        calendar($manager, $this->music)
            ->assertSeeHtml('aria-label="More calendar options"')
            ->assertSee('Calendar settings')
            ->assertDontSeeLivewire(SectionCalendarSettings::class)
            ->call('openSettings')
            ->assertSet('settingsOpen', true)
            ->assertSeeLivewire(SectionCalendarSettings::class)
            ->assertSee('Calendar modules')
            ->call('closeSettings')
            ->assertSet('settingsOpen', false)
            ->assertDontSeeLivewire(SectionCalendarSettings::class);
    }

    calendar($member, $this->music)
        ->assertDontSeeHtml('More calendar options')
        ->assertDontSee('Calendar settings')
        ->call('openSettings')
        ->assertForbidden();
});

it('the agenda lists upcoming entries with time, venue and their content', function () {
    $member = person($this->music);
    $date = $this->today->addDays(3);
    $sunday = entry([$this->music, $this->media], [
        'date' => $date->format('Y-m-d'), 'starts_at' => '10:30', 'ends_at' => '12:30', 'title' => 'Sunday Service', 'venue' => 'Main hall',
    ]);
    entry([$this->media], ['date' => $date->format('Y-m-d'), 'title' => 'Media only']);
    entry([$this->music], ['date' => $this->today->subDays(3)->format('Y-m-d'), 'title' => 'Old rehearsal']);
    CalendarEntry::factory()->holiday()->create(['date' => $this->today->addDays(5)->format('Y-m-d'), 'title' => 'Bank holiday']);
    $setlist = textModule($this->music, 'Setlist');
    CalendarText::create(['calendar_module_id' => $setlist->id, 'calendar_entry_id' => $sunday->id, 'body' => '<p>Songs</p>']);

    calendar($member, $this->music)
        ->assertSet('view', 'agenda')
        ->assertSee($date->format('F Y'))
        ->assertSeeInOrder(['10:30–12:30', 'Sunday Service', 'Main hall', 'Setlist', 'Songs'])
        ->assertSee('Bank holiday')
        ->assertSee('(holiday)')
        ->assertDontSee('Media only')
        ->assertDontSee('Old rehearsal');
});

it('is empty-state friendly and pages 50 at a time', function () {
    $member = person($this->music);

    calendar($member, $this->music)->assertSee('Nothing on the calendar yet.');

    foreach (range(1, 55) as $i) {
        entry([$this->music], ['date' => $this->today->addDays($i)->format('Y-m-d'), 'title' => sprintf('Event %02d', $i)]);
    }

    calendar($member, $this->music)
        ->assertSee('Event 50')->assertDontSee('Event 51')->assertSee('Load more')
        ->call('loadMore')
        ->assertSee('Event 55')->assertDontSee('Load more');
});

it('show past lists past entries', function () {
    $member = person($this->music);
    entry([$this->music], ['date' => $this->today->subDays(3)->format('Y-m-d'), 'title' => 'Old rehearsal']);
    entry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Next rehearsal']);

    calendar($member, $this->music)
        ->set('showPast', true)
        ->assertSee('Old rehearsal')
        ->assertDontSee('Next rehearsal');
});

it('shows a month grid', function () {
    $member = person($this->music);
    entry([$this->music], ['date' => $this->today->format('Y-m-d'), 'title' => 'Today thing']);

    calendar($member, $this->music)
        ->set('view', 'month')
        ->assertSee('portal-month__grid', false)
        ->assertSee('Today thing')
        ->set('view', 'bogus')
        ->assertSet('view', 'agenda');
});

it('opening an entry shows own and shared modules', function () {
    $member = person($this->music);
    $sunday = entry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Sunday Service']);
    $setlist = textModule($this->music, 'Setlist');
    $shots = textModule($this->media, 'Camera plan', [$this->music]);
    $private = textModule($this->media, 'Media private');
    CalendarText::create(['calendar_module_id' => $setlist->id, 'calendar_entry_id' => $sunday->id, 'body' => '<p>Amazing grace</p>']);
    CalendarText::create(['calendar_module_id' => $shots->id, 'calendar_entry_id' => $sunday->id, 'body' => '<p>Wide shot</p>']);
    CalendarText::create(['calendar_module_id' => $private->id, 'calendar_entry_id' => $sunday->id, 'body' => '<p>Secret</p>']);

    calendar($member, $this->music)
        ->call('openEntry', $sunday->id)
        ->assertSet('openEntryId', $sunday->id)
        ->assertSeeInOrder(['Setlist', 'Amazing grace', 'Shared by Media', 'Camera plan', 'Wide shot'])
        ->assertDontSee('Secret')
        ->call('closeEntry')
        ->assertSet('openEntryId', null);
});

it('404s an entry not on the section calendar', function () {
    $member = person($this->music);
    $foreign = entry([$this->media], ['date' => $this->today->addDays(3)->format('Y-m-d')]);

    calendar($member, $this->music)->call('openEntry', $foreign->id)->assertNotFound();
});

it('404s a non-member', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(SectionCalendar::class, ['sectionSlug' => $this->music->slug])
        ->assertNotFound();
});

it('a Portal Admin saves a Setlist with links and it renders sanitised', function () {
    $admin = person($this->music, PortalRole::Admin);
    $sunday = entry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $setlist = textModule($this->music, 'Setlist');

    calendar($admin, $this->music)
        ->call('openEntry', $sunday->id)
        ->assertSee('Edit Setlist')
        ->call('saveText', $setlist->id, $sunday->id, '<p><strong>Key</strong> of G <a href="https://chords.test/x">chords</a> <a href="javascript:alert(1)">bad</a><script>alert(2)</script></p>')
        ->assertSeeHtml('<a href="https://chords.test/x" target="_blank" rel="noopener noreferrer">chords</a>')
        ->assertSeeHtml('<strong>Key</strong>')
        ->assertDontSeeHtml('javascript:')
        ->assertDontSeeHtml('<script>alert(2)');

    expect(CalendarText::query()->where('calendar_module_id', $setlist->id)->value('body'))->not->toContain('script');
});

it('an admin edits through the rich editor', function () {
    $admin = person($this->music, PortalRole::Admin);
    $sunday = entry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $setlist = textModule($this->music, 'Setlist');

    calendar($admin, $this->music)
        ->call('openEntry', $sunday->id)
        ->call('editText', $setlist->id)
        ->assertSet('editingModuleId', $setlist->id)
        ->set('textData.body', '<p>From the editor</p>')
        ->call('saveEditing')
        ->assertSet('editingModuleId', null)
        ->assertSee('From the editor');
});

it('a member cannot save text', function () {
    $member = person($this->music);
    $sunday = entry([$this->music], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $setlist = textModule($this->music, 'Setlist');

    calendar($member, $this->music)
        ->call('openEntry', $sunday->id)
        ->assertDontSee('Edit Setlist')
        ->call('saveText', $setlist->id, $sunday->id, '<p>Hi</p>')
        ->assertForbidden();

    expect(CalendarText::count())->toBe(0);
});

it('an admin cannot write another team\'s module through their own section', function () {
    $admin = person($this->music, PortalRole::Admin);
    $sunday = entry([$this->music, $this->media], ['date' => $this->today->addDays(3)->format('Y-m-d')]);
    $theirs = textModule($this->media, 'Camera plan', [$this->music]);

    calendar($admin, $this->music)->call('saveText', $theirs->id, $sunday->id, '<p>Hi</p>')->assertNotFound();

    expect(CalendarText::count())->toBe(0);
});

function calendarManager(array $extra = []): User
{
    Permission::findOrCreate('Manage:CalendarEntry');
    $user = User::factory()->create();
    $user->givePermissionTo('Manage:CalendarEntry');

    foreach ($extra as $permission) {
        Permission::findOrCreate($permission);
        $user->givePermissionTo($permission);
    }

    return $user;
}

it('the tab has one New entry button', function () {
    calendar(person($this->music, PortalRole::Admin), $this->music)
        ->assertActionVisible('newEntry')
        ->assertActionHasLabel('newEntry', 'New entry')
        ->assertActionDoesNotExist('newTeamEntry')
        ->assertDontSee('New team entry');

    calendar(person($this->music), $this->music)->assertActionHidden('newEntry')->assertDontSee('New entry');
});

it('a Portal Admin goes straight to the team entry form', function () {
    $admin = person($this->music, PortalRole::Admin);
    $date = $this->today->addDays(4)->format('Y-m-d');

    calendar($admin, $this->music)
        ->mountAction('newEntry')
        ->assertFormFieldHidden('kind')
        ->assertFormFieldHidden('type')
        ->assertFormFieldHidden('section_ids')
        ->assertFormFieldVisible('title')
        ->assertMountedActionModalSee('Add team entry')
        ->assertMountedActionModalDontSee('Add public entry');

    calendar($admin, $this->music)
        ->callAction('newEntry', ['date' => $date, 'title' => 'Band rehearsal', 'starts_at' => '19:30', 'venue' => 'Studio'])
        ->assertHasNoErrors()
        ->assertSee('Band rehearsal');

    $entry = CalendarEntry::query()->where('title', 'Band rehearsal')->firstOrFail();
    expect($entry->owner_section_id)->toBe($this->music->id)
        ->and($entry->sections()->pluck('portal_sections.id')->all())->toBe([$this->music->id]);
});

it('a Portal Admin cannot sneak a public entry in', function () {
    $admin = person($this->music, PortalRole::Admin);

    calendar($admin, $this->music)
        ->callAction('newEntry', ['kind' => 'public', 'type' => 'holiday', 'date' => $this->today->addDays(4)->format('Y-m-d'), 'title' => 'Sneaky']);

    expect(CalendarEntry::query()->where('title', 'Sneaky')->firstOrFail()->owner_section_id)->toBe($this->music->id);
});

it('a calendar manager who is not a member goes straight to the public entry form', function () {
    $manager = calendarManager(['ViewAll:PortalSection']);
    $date = $this->today->addDays(4)->format('Y-m-d');

    calendar($manager, $this->music)
        ->mountAction('newEntry')
        ->assertFormFieldHidden('kind')
        ->assertFormFieldVisible('type')
        ->assertFormFieldVisible('section_ids')
        ->assertMountedActionModalSee('Add public entry')
        ->assertMountedActionModalDontSee('Add team entry');

    calendar($manager, $this->music)
        ->callAction('newEntry', ['date' => $date, 'type' => 'event', 'title' => 'All church', 'section_ids' => [$this->music->id, $this->media->id]])
        ->assertHasNoErrors();

    $entry = CalendarEntry::query()->where('title', 'All church')->firstOrFail();
    expect($entry->owner_section_id)->toBeNull()
        ->and($entry->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$this->music->id, $this->media->id]);
});

it('a Portal Admin who manages the calendar chooses team or public first', function () {
    $both = person($this->music, PortalRole::Admin);
    $both->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry'));
    $date = $this->today->addDays(4)->format('Y-m-d');

    calendar($both, $this->music)
        ->mountAction('newEntry')
        ->assertFormFieldVisible('kind')
        ->assertFormFieldHidden('title')
        ->fillForm(['kind' => 'team'])
        ->assertFormFieldVisible('title')
        ->assertFormFieldHidden('type')
        ->fillForm(['kind' => 'public'])
        ->assertFormFieldVisible('type')
        ->assertFormFieldVisible('section_ids')
        ->assertSchemaStateSet(['type' => 'event', 'date' => $this->today->format('Y-m-d'), 'section_ids' => [$this->music->id]])
        ->assertMountedActionModalSee(['New entry', 'Add team entry', 'Add public entry']);

    calendar($both, $this->music)
        ->callAction('newEntry', ['title' => 'No choice', 'date' => $date])
        ->assertHasActionErrors(['kind' => 'required']);

    calendar($both, $this->music)
        ->callAction('newEntry', ['kind' => 'team', 'date' => $date, 'title' => 'Team night'])
        ->assertHasNoErrors();
    calendar($both, $this->music)
        ->callAction('newEntry', ['kind' => 'public', 'type' => 'event', 'date' => $date, 'title' => 'Church night', 'section_ids' => [$this->media->id]])
        ->assertHasNoErrors();

    expect(CalendarEntry::query()->where('title', 'Team night')->firstOrFail()->owner_section_id)->toBe($this->music->id)
        ->and(CalendarEntry::query()->where('title', 'Church night')->firstOrFail()->owner_section_id)->toBeNull();
});

it('a team entry keeps today as the earliest date', function () {
    calendar(person($this->music, PortalRole::Admin), $this->music)
        ->callAction('newEntry', ['date' => $this->today->subDay()->format('Y-m-d'), 'title' => 'Yesterday'])
        ->assertHasActionErrors(['date']);

    expect(CalendarEntry::query()->where('title', 'Yesterday')->exists())->toBeFalse();
});

it('settings: add, rename, reorder, delete and share a module', function () {
    $admin = person($this->music, PortalRole::Admin);
    $rota = $this->music->modules()->where('kind', 'rota')->firstOrFail();

    $page = settings($admin, $this->music)->assertSee('Rota')->call('addModule', 'Setlist');
    $setlist = $this->music->modules()->where('name', 'Setlist')->firstOrFail();

    $page->call('rename', $setlist->id, 'Songs')
        ->assertSee('Songs')
        ->assertSeeHtml('Delete “Songs”? Its notes on every entry will be deleted.');
    expect($setlist->refresh()->name)->toBe('Songs');

    $page->call('reorder', [$setlist->id, $rota->id]);
    expect($this->music->modules()->pluck('id')->all())->toBe([$setlist->id, $rota->id]);

    $page->call('share', $setlist->id, [$this->media->id]);
    expect($setlist->sharedWith()->pluck('portal_sections.id')->all())->toBe([$this->media->id]);
    $page->assertSeeHtml('Shared with Media')->assertSeeHtml('M15 12a3 3 0 1 1-6 0')->assertSee('Shared');

    $page->call('share', $setlist->id, []);
    expect($setlist->sharedWith()->count())->toBe(0);
    $page->assertSeeHtml('M6.228 6.228 3 3')->assertSee('Private')->assertDontSee('Shared with');

    $page->call('delete', $setlist->id);
    expect(CalendarModule::find($setlist->id))->toBeNull();
});

it('settings: sharing is a button that opens a team list', function () {
    $admin = person($this->music, PortalRole::Admin);
    $youth = PortalSection::factory()->create(['name' => 'Youth', 'sort' => 3]);
    $rota = $this->music->modules()->where('kind', CalendarModuleKind::Rota->value)->firstOrFail();
    $setlist = textModule($this->music, 'Setlist', [$this->media, $youth]);

    $page = settings($admin, $this->music)
        ->assertDontSeeHtml('<details')
        ->assertSeeHtml('aria-label="Shared, sharing for Setlist: shared with Media, Youth"')
        ->assertSeeHtml('aria-label="Private, sharing for Rota: private"')
        ->assertDontSeeHtml('aria-haspopup="true"')
        ->assertSeeHtml('x-on:keydown.escape')
        ->assertSeeHtml('wire:key="share-'.$setlist->id.'"');

    $page->call('share', $rota->id, [$youth->id]);
    expect($rota->sharedWith()->pluck('portal_sections.id')->all())->toBe([$youth->id]);
    $page->assertSeeHtml('aria-label="Shared, sharing for Rota: shared with Youth"');
});

it('settings: the Rota module has no delete', function () {
    $admin = person($this->music, PortalRole::Admin);
    $rota = $this->music->modules()->where('kind', CalendarModuleKind::Rota->value)->firstOrFail();

    settings($admin, $this->music)
        ->assertDontSeeHtml('wire:click="delete('.$rota->id.')"')
        ->assertSeeHtml('portal-cal-settings__delete-slot')
        ->call('delete', $rota->id);

    expect(CalendarModule::find($rota->id))->not->toBeNull();
});

it('settings: another section\'s module id is a 404', function () {
    $admin = person($this->music, PortalRole::Admin);
    $theirs = textModule($this->media, 'Camera plan');

    settings($admin, $this->music)->call('rename', $theirs->id, 'Mine now')->assertNotFound();

    expect($theirs->refresh()->name)->toBe('Camera plan');
});

it('a Portal Admin edits their team entry from the pop-up', function () {
    $admin = person($this->music, PortalRole::Admin);
    $entry = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Rehearsal']);
    $newDate = $this->today->addDays(5)->format('Y-m-d');

    calendar($admin, $this->music)
        ->call('openEntry', $entry->id)
        ->assertActionVisible('editTeamEntry')
        ->assertActionVisible('deleteTeamEntry')
        ->assertSee(['Edit entry', 'Delete entry'])
        ->callAction('editTeamEntry', ['date' => $newDate, 'title' => 'Band practice', 'starts_at' => '18:00', 'ends_at' => '20:00', 'venue' => 'Hall'])
        ->assertHasNoErrors()
        ->assertSee('Band practice');

    expect($entry->refresh())
        ->title->toBe('Band practice')
        ->venue->toBe('Hall')
        ->starts_at->toStartWith('18:00')
        ->and($entry->date->format('Y-m-d'))->toBe($newDate)
        ->and($entry->sections->pluck('id')->all())->toBe([$this->music->id]);
});

it('a Portal Admin edits this and following of their team series from the pop-up', function () {
    $admin = person($this->music, PortalRole::Admin);
    $series = app(CalendarSeriesService::class)->create($admin, [
        'title' => 'Practice', 'starts_on' => $this->today->addDay()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], $this->music);
    $entries = $series->entries()->orderBy('date')->get();

    calendar($admin, $this->music)
        ->call('openEntry', $entries[1]->id)
        ->mountAction('editTeamEntry')
        ->assertFormFieldVisible('scope')
        ->assertFormFieldVisible('date')
        ->fillForm(['scope' => 'following'])
        ->assertFormFieldHidden('date')
        ->callMountedAction()
        ->assertHasNoErrors();

    calendar($admin, $this->music)
        ->call('openEntry', $entries[1]->id)
        ->callAction('editTeamEntry', ['scope' => 'following', 'title' => 'Evening practice', 'starts_at' => '19:00'])
        ->assertHasNoErrors();

    expect($entries[0]->refresh()->title)->toBe('Practice')
        ->and($entries[1]->refresh()->title)->toBe('Evening practice')
        ->and($entries[2]->refresh()->title)->toBe('Evening practice')
        ->and($entries[1]->calendar_series_id)->not->toBe($series->id);
});

it('a Portal Admin deletes their team entry from the pop-up, with its rota dates and notes', function () {
    $admin = person($this->music, PortalRole::Admin);
    $entry = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->addDays(3)->format('Y-m-d')]);
    $rota = Rota::factory()->create(['portal_section_id' => $this->music->id]);
    RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $entry->id]);
    CalendarText::create(['calendar_module_id' => textModule($this->music, 'Setlist')->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>x</p>']);

    calendar($admin, $this->music)
        ->call('openEntry', $entry->id)
        ->callAction('deleteTeamEntry')
        ->assertSet('openEntryId', null);

    expect(CalendarEntry::query()->whereKey($entry->id)->exists())->toBeFalse()
        ->and(RotaDate::count())->toBe(0)
        ->and(CalendarText::count())->toBe(0);
});

function teamSeries(User $admin, PortalSection $section): array
{
    $series = app(CalendarSeriesService::class)->create($admin, [
        'title' => 'Practice', 'starts_on' => PortalTime::today()->addDay()->format('Y-m-d'),
        'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 3], 'section_ids' => [],
    ], $section);
    $past = CalendarEntry::factory()->create([
        'calendar_series_id' => $series->id, 'owner_section_id' => $section->id,
        'date' => PortalTime::today()->subDays(7)->format('Y-m-d'),
    ]);

    return [$series, $past, $series->entries()->where('id', '!=', $past->id)->orderBy('date')->get()];
}

it('a Portal Admin deletes just one series entry from the pop-up', function () {
    $admin = person($this->music, PortalRole::Admin);
    [, , $entries] = teamSeries($admin, $this->music);
    $before = CalendarEntry::count();

    calendar($admin, $this->music)
        ->call('openEntry', $entries[1]->id)
        ->mountAction('deleteTeamEntry')
        ->assertFormFieldVisible('scope')
        ->callMountedAction(['scope' => 'this'])
        ->assertSet('openEntryId', null);

    expect(CalendarEntry::count())->toBe($before - 1)
        ->and(CalendarEntry::find($entries[1]->id))->toBeNull()
        ->and(CalendarEntry::find($entries[2]->id))->not->toBeNull();
});

it('a Portal Admin deletes this and following series entries from the pop-up, keeping earlier and past ones', function () {
    $admin = person($this->music, PortalRole::Admin);
    [$series, $past, $entries] = teamSeries($admin, $this->music);
    $rota = Rota::factory()->create(['portal_section_id' => $this->music->id]);
    RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $entries[2]->id]);

    calendar($admin, $this->music)
        ->call('openEntry', $entries[1]->id)
        ->callAction('deleteTeamEntry', ['scope' => 'following'])
        ->assertSet('openEntryId', null);

    expect(CalendarEntry::where('calendar_series_id', $series->id)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$past->id, $entries[0]->id])->sort()->values()->all())
        ->and(RotaDate::count())->toBe(0);
});

it('hides the scope choice for an entry outside a series', function () {
    $admin = person($this->music, PortalRole::Admin);
    $entry = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->addDays(3)->format('Y-m-d')]);

    calendar($admin, $this->music)->call('openEntry', $entry->id)
        ->mountAction('deleteTeamEntry')
        ->assertFormFieldHidden('scope');
});

it('refuses deleting following to a plain member and to another team\'s admin', function () {
    $admin = person($this->music, PortalRole::Admin);
    [$series, , $entries] = teamSeries($admin, $this->music);
    $member = person($this->music);
    $otherAdmin = person($this->media, PortalRole::Admin);
    $before = CalendarEntry::count();

    calendar($member, $this->music)->call('openEntry', $entries[0]->id)
        ->assertActionHidden('deleteTeamEntry')
        ->call('deleteTeamEntry', 'following');
    calendar($otherAdmin, $this->media)->call('openEntry', $entries[0]->id)->call('deleteTeamEntry', 'following');

    expect(CalendarEntry::count())->toBe($before);
});

it('cuts a series off at the portal timezone date', function () {
    config(['portal.timezone' => 'Pacific/Auckland']);
    $admin = person($this->music, PortalRole::Admin);
    [$series, , $entries] = teamSeries($admin, $this->music);

    calendar($admin, $this->music)->call('openEntry', $entries[1]->id)
        ->callAction('deleteTeamEntry', ['scope' => 'following']);

    expect($series->entries()->whereDate('date', '>=', $entries[1]->date->format('Y-m-d'))->exists())->toBeFalse()
        ->and($series->entries()->whereKey($entries[0]->id)->exists())->toBeTrue()
        ->and($series->refresh()->until->format('Y-m-d'))->toBe($entries[1]->date->subDay()->format('Y-m-d'));
});

it('offers no edit or delete on central, other teams\', past entries or to plain members', function () {
    $admin = person($this->music, PortalRole::Admin);
    $member = person($this->music);
    $central = entry([$this->music], ['owner_section_id' => null, 'date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Central']);
    $theirs = entry([$this->music, $this->media], ['owner_section_id' => $this->media->id, 'date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Theirs']);
    $past = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->subDays(3)->format('Y-m-d'), 'title' => 'Past']);
    $own = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->addDays(3)->format('Y-m-d'), 'title' => 'Own']);

    foreach ([[$admin, $central], [$admin, $theirs], [$admin, $past], [$member, $own]] as [$user, $entry]) {
        calendar($user, $this->music)
            ->call('openEntry', $entry->id)
            ->assertActionHidden('editTeamEntry')
            ->assertActionHidden('deleteTeamEntry')
            ->assertDontSee('Edit entry');

        calendar($user, $this->music)->call('openEntry', $entry->id)
            ->call('updateTeamEntry', ['title' => 'Hacked', 'date' => $entry->date->format('Y-m-d')]);
        calendar($user, $this->music)->call('openEntry', $entry->id)->call('deleteTeamEntry');
    }

    expect(CalendarEntry::query()->where('title', 'Hacked')->exists())->toBeFalse()
        ->and(CalendarEntry::count())->toBe(4);
});

it('the edit and delete actions refuse without an open entry the section owns', function () {
    $admin = person($this->music, PortalRole::Admin);
    $theirs = entry([$this->music, $this->media], ['owner_section_id' => $this->media->id, 'date' => $this->today->addDays(3)->format('Y-m-d')]);

    $component = calendar($admin, $this->music)->call('openEntry', $theirs->id);

    expect(fn () => $component->instance()->updateTeamEntry(['title' => 'Hacked', 'date' => $theirs->date->format('Y-m-d')]))
        ->toThrow(NotFoundHttpException::class);
    expect(fn () => $component->instance()->deleteTeamEntry())
        ->toThrow(NotFoundHttpException::class);
    expect($theirs->refresh()->title)->not->toBe('Hacked');
});

it('Esc and clicking outside do not close the pop-up while a text edit or a nested dialog is open', function () {
    $admin = person($this->music, PortalRole::Admin);
    $entry = entry([$this->music], ['owner_section_id' => $this->music->id, 'date' => $this->today->addDays(3)->format('Y-m-d')]);
    $setlist = textModule($this->music, 'Setlist');

    calendar($admin, $this->music)
        ->call('openEntry', $entry->id)
        ->assertSeeHtml('x-on:keydown.escape.window="dismissUnlessBusy()" x-on:click.self="dismissUnlessBusy()"')
        ->call('editText', $setlist->id)
        ->set('textData.body', '<p>Unsaved</p>')
        ->call('dismissEntry')
        ->assertSet('openEntryId', $entry->id)
        ->assertSet('editingModuleId', $setlist->id)
        ->call('saveEditing')
        ->assertSee('Unsaved')
        ->mountAction('editTeamEntry')
        ->call('dismissEntry')
        ->assertSet('openEntryId', $entry->id);

    calendar($admin, $this->music)
        ->call('openEntry', $entry->id)
        ->call('dismissEntry')
        ->assertSet('openEntryId', null);
});
