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
use App\Models\User;
use App\Portal\PortalTime;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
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

it('Calendar settings is only for Portal Admins', function () {
    $admin = person($this->music, PortalRole::Admin);
    $member = person($this->music);

    $page = Livewire::actingAs($admin)->test(SectionPage::class, ['slug' => $this->music->slug]);
    expect(array_keys($page->instance()->tabs()))->toBe(['calendar', 'calendar-settings']);
    $page->call('selectTab', 'calendar-settings')->assertSeeLivewire(SectionCalendarSettings::class);

    Livewire::actingAs($member)->test(SectionPage::class, ['slug' => $this->music->slug])
        ->call('selectTab', 'calendar-settings')->assertSet('tab', 'calendar');

    settings($member, $this->music)->assertForbidden();
});

it('the agenda lists upcoming entries with time, venue and team badges', function () {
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
        ->assertSee(mb_strtoupper($date->format('F Y')))
        ->assertSeeInOrder(['10:30–12:30', 'Sunday Service', 'Main hall', 'Music', 'Media', 'Setlist'])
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

it('a new team entry from the tab is linked to the section', function () {
    $admin = person($this->music, PortalRole::Admin);
    $date = $this->today->addDays(4)->format('Y-m-d');

    calendar($admin, $this->music)
        ->assertActionVisible('newTeamEntry')
        ->assertActionHidden('newEntry')
        ->callAction('newTeamEntry', ['date' => $date, 'title' => 'Band rehearsal', 'starts_at' => '19:30', 'venue' => 'Studio'])
        ->assertHasNoErrors()
        ->assertSee('Band rehearsal');

    $entry = CalendarEntry::query()->where('title', 'Band rehearsal')->firstOrFail();
    expect($entry->owner_section_id)->toBe($this->music->id)
        ->and($entry->sections()->pluck('portal_sections.id')->all())->toBe([$this->music->id]);

    calendar(person($this->music), $this->music)->assertActionHidden('newTeamEntry')->assertDontSee('New team entry');
});

it('Manage calendar holders get New entry', function () {
    Permission::findOrCreate('Manage:CalendarEntry');
    $manager = person($this->music);
    $manager->givePermissionTo('Manage:CalendarEntry');
    $date = $this->today->addDays(4)->format('Y-m-d');

    calendar($manager, $this->music)
        ->assertActionVisible('newEntry')
        ->callAction('newEntry', ['date' => $date, 'type' => 'event', 'title' => 'All church', 'section_ids' => [$this->music->id, $this->media->id]])
        ->assertHasNoErrors();

    $entry = CalendarEntry::query()->where('title', 'All church')->firstOrFail();
    expect($entry->owner_section_id)->toBeNull()
        ->and($entry->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$this->music->id, $this->media->id]);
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
    $page->assertSee('Shared with Media');

    $page->call('share', $setlist->id, []);
    expect($setlist->sharedWith()->count())->toBe(0);
    $page->assertSee('Private');

    $page->call('delete', $setlist->id);
    expect(CalendarModule::find($setlist->id))->toBeNull();
});

it('settings: the Rota module has no delete', function () {
    $admin = person($this->music, PortalRole::Admin);
    $rota = $this->music->modules()->where('kind', CalendarModuleKind::Rota->value)->firstOrFail();

    settings($admin, $this->music)
        ->assertDontSeeHtml('wire:click="delete('.$rota->id.')"')
        ->call('delete', $rota->id);

    expect(CalendarModule::find($rota->id))->not->toBeNull();
});

it('settings: another section\'s module id is a 404', function () {
    $admin = person($this->music, PortalRole::Admin);
    $theirs = textModule($this->media, 'Camera plan');

    settings($admin, $this->music)->call('rename', $theirs->id, 'Mine now')->assertNotFound();

    expect($theirs->refresh()->name)->toBe('Camera plan');
});
