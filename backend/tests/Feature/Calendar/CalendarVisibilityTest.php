<?php

namespace Tests\Feature\Calendar\CalendarVisibilityTest;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Calendar\CalendarDirectory;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    $this->music = PortalSection::factory()->create(['name' => 'Music', 'sort' => 1]);
    $this->media = PortalSection::factory()->create(['name' => 'Media', 'sort' => 2]);
    $this->ushers = PortalSection::factory()->create(['name' => 'Ushers', 'sort' => 3]);
    $this->dir = app(CalendarDirectory::class);
});

function vMember(PortalSection $section): User
{
    $user = User::factory()->create();
    Members::add($section, $user);

    return $user;
}

function vEntry(array $sections, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create(array_merge(['date' => '2026-03-01'], $extra));
    $entry->sections()->attach(array_map(fn ($s) => $s->id, $sections));

    return $entry;
}

function vText(PortalSection $section, CalendarEntry $entry, string $name, string $body, array $sharedWith = [], int $sort = 5): CalendarModule
{
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => $sort]);
    $module->sharedWith()->attach(array_map(fn ($s) => $s->id, $sharedWith));
    CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => $body]);

    return $module;
}

function vRange(): array
{
    return [CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')];
}

function vNames($modules): array
{
    return collect($modules)->map(fn ($m) => $m['module']->name)->all();
}

it('members see entries linked to their section and holidays only', function () {
    $mine = vEntry([$this->music], ['title' => 'Mine', 'date' => '2026-03-08', 'starts_at' => '10:00']);
    $earlier = vEntry([$this->music], ['title' => 'Earlier', 'date' => '2026-03-08', 'starts_at' => '09:00']);
    vEntry([$this->media], ['title' => 'Theirs']);
    $holiday = CalendarEntry::factory()->holiday()->create(['title' => 'Bank', 'date' => '2026-03-02']);
    CalendarEntry::factory()->create(['title' => 'Unlinked', 'date' => '2026-03-03']);
    vEntry([$this->music], ['title' => 'Out of range', 'date' => '2027-03-01']);

    [$from, $to] = vRange();
    $titles = $this->dir->entriesFor(vMember($this->music), $this->music, $from, $to)->pluck('title')->all();

    expect($titles)->toBe(['Bank', 'Earlier', 'Mine']);
});

it('404s for a section the viewer cannot see', function () {
    [$from, $to] = vRange();

    expect(fn () => $this->dir->entriesFor(vMember($this->media), $this->music, $from, $to))
        ->toThrow(NotFoundHttpException::class);
});

it('shows own modules but not another team\'s private module', function () {
    $entry = vEntry([$this->music, $this->media]);
    vText($this->music, $entry, 'Music notes', '<p>m</p>');
    vText($this->media, $entry, 'Media private', '<p>x</p>');

    $modules = $this->dir->modulesFor(vMember($this->music), $this->music, $entry);

    expect(vNames($modules))->toBe(['Music notes'])
        ->and($modules[0]['own'])->toBeTrue()
        ->and($modules[0]['team']->is($this->music))->toBeTrue()
        ->and($modules[0]['data'])->toHaveKey('html');
});

it('shows a module shared with Media to Media on a shared entry, after own modules', function () {
    $entry = vEntry([$this->music, $this->media]);
    vText($this->music, $entry, 'Music shared', '<p>m</p>', [$this->media], 1);
    vText($this->media, $entry, 'Media own', '<p>x</p>', [], 9);

    $modules = $this->dir->modulesFor(vMember($this->media), $this->media, $entry);

    expect(vNames($modules))->toBe(['Media own', 'Music shared'])
        ->and($modules[1]['own'])->toBeFalse()
        ->and($modules[1]['team']->is($this->music))->toBeTrue();
});

it('does not show a shared module on an entry Media is not linked to', function () {
    $entry = vEntry([$this->music]);
    vText($this->music, $entry, 'Music shared', '<p>m</p>', [$this->media]);

    expect($this->dir->modulesFor(vMember($this->media), $this->media, $entry))->toBe([]);
});

it('does not show a module shared with Media when the other team is not linked to the entry', function () {
    $entry = vEntry([$this->media]);
    $module = vText($this->music, $entry, 'Stale', '<p>m</p>', [$this->media]);

    expect($this->dir->modulesFor(vMember($this->media), $this->media, $entry))->toBe([]);
});

it('shares in one direction only', function () {
    $entry = vEntry([$this->music, $this->media]);
    vText($this->music, $entry, 'Music shared', '<p>m</p>', [$this->media]);
    vText($this->media, $entry, 'Media private', '<p>x</p>');

    expect(vNames($this->dir->modulesFor(vMember($this->music), $this->music, $entry)))->toBe(['Music shared']);
});

it('shows Ushers with nothing shared the entry and their own modules only', function () {
    $entry = vEntry([$this->music, $this->ushers]);
    vText($this->music, $entry, 'Music private', '<p>m</p>');
    vText($this->ushers, $entry, 'Usher notes', '<p>u</p>');
    $ushers = vMember($this->ushers);

    [$from, $to] = vRange();
    expect($this->dir->entriesFor($ushers, $this->ushers, $from, $to)->pluck('id')->all())->toBe([$entry->id])
        ->and(vNames($this->dir->modulesFor($ushers, $this->ushers, $entry)))->toBe(['Usher notes']);
});

it('lets ViewAll see the section view', function () {
    $entry = vEntry([$this->music]);
    vText($this->music, $entry, 'Music notes', '<p>m</p>');
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));

    [$from, $to] = vRange();
    expect($this->dir->entriesFor($viewer, $this->music, $from, $to))->toHaveCount(1)
        ->and(vNames($this->dir->modulesFor($viewer, $this->music, $entry)))->toBe(['Music notes']);
});

it('shows a Manage calendar holder who is not a member no module content', function () {
    $entry = vEntry([$this->music]);
    vText($this->music, $entry, 'Music notes', '<p>m</p>');
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));

    [$from, $to] = vRange();
    expect($this->dir->entriesFor($viewer, $this->music, $from, $to))->toHaveCount(1)
        ->and($this->dir->modulesFor($viewer, $this->music, $entry))->toBe([]);
});

it('404s on a tampered entry id from another section', function () {
    $other = vEntry([$this->media]);
    $own = vEntry([$this->music]);
    $user = vMember($this->music);

    expect($this->dir->findEntry($user, $this->music, $own->id)->is($own))->toBeTrue();
    expect(fn () => $this->dir->findEntry($user, $this->music, $other->id))->toThrow(NotFoundHttpException::class);
    expect(fn () => $this->dir->findEntry($user, $this->music, 999999))->toThrow(NotFoundHttpException::class);
});

it('returns nothing for holidays and skips modules with nothing to show', function () {
    $holiday = CalendarEntry::factory()->holiday()->create(['date' => '2026-03-02']);
    $user = vMember($this->music);
    expect($this->dir->modulesFor($user, $this->music, $holiday))->toBe([]);

    $entry = vEntry([$this->music]);

    expect($this->dir->modulesFor($user, $this->music, $entry))->toBe([]);
});

it('does not show unpublished rota changes', function () {
    $entry = vEntry([$this->music]);
    $published = Rota::factory()->published()->create(['portal_section_id' => $this->music->id, 'name' => 'Sunday']);
    $draft = Rota::factory()->create(['portal_section_id' => $this->music->id, 'name' => 'Draft']);
    $row = fn (Rota $r, string $who) => RotaPublishedAssignment::create([
        'rota_id' => $r->id, 'calendar_entry_id' => $entry->id, 'date' => '2026-03-01', 'label' => 'x',
        'role_name' => 'Vocals', 'role_sort' => 1, 'person_name' => $who,
    ]);
    $row($published, 'Visible Vic');
    $row($draft, 'Hidden Hal');

    $modules = $this->dir->modulesFor(vMember($this->music), $this->music, $entry);

    expect($modules)->toHaveCount(1)
        ->and(json_encode($modules[0]['data']))->toContain('Visible Vic')->not->toContain('Hidden Hal');
});
