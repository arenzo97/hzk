<?php

namespace Tests\Feature\Calendar\CalendarModulesTest;

use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarHtml;
use App\Portal\Calendar\CalendarModules;
use App\Portal\Calendar\Modules\ModuleTypes;
use App\Portal\Calendar\Modules\RotaModule;
use App\Portal\Calendar\Modules\TextModule;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function adminOf(PortalSection $section): User
{
    $user = User::factory()->create();
    Members::add($section, $user, PortalRole::Admin);

    return $user;
}

function textModule(PortalSection $section, string $name = 'Notes'): CalendarModule
{
    return CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => $name, 'sort' => 5]);
}

function linkedEntry(PortalSection $section, array $extra = []): CalendarEntry
{
    $entry = CalendarEntry::factory()->create(array_merge(['date' => '2026-03-01'], $extra));
    $entry->sections()->attach($section->id);

    return $entry;
}

it('gives a new section one private Rota module', function () {
    $section = PortalSection::factory()->create();

    $modules = $section->modules()->get();

    expect($modules)->toHaveCount(1)
        ->and($modules->first()->kind)->toBe(CalendarModuleKind::Rota)
        ->and($modules->first()->sharedWith()->count())->toBe(0);
});

it('refuses a second Rota module', function () {
    $section = PortalSection::factory()->create();

    expect(fn () => CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'rota', 'name' => 'Again', 'sort' => 1]))
        ->toThrow(QueryException::class);
});

it('cannot delete the Rota module', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $rota = CalendarModule::where('portal_section_id', $section->id)->where('kind', 'rota')->first();

    expect(fn () => app(CalendarModules::class)->delete($admin, $rota))->toThrow(InvalidArgumentException::class);
    expect($rota->fresh())->not->toBeNull();
});

it('lets Portal Admins add, rename, reorder and delete text modules but not members', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $member = User::factory()->create();
    Members::add($section, $member);
    $svc = app(CalendarModules::class);

    $a = $svc->addText($admin, $section, 'Setlist notes');
    $b = $svc->addText($admin, $section, 'Parking');
    expect($a->kind)->toBe(CalendarModuleKind::Text)->and($b->sort)->toBeGreaterThan($a->sort);

    $svc->rename($admin, $a, 'Songs');
    expect($a->fresh()->name)->toBe('Songs');

    $svc->reorder($admin, $section, [$b->id, $a->id]);
    expect($b->fresh()->sort)->toBeLessThan($a->fresh()->sort);

    $svc->delete($admin, $a);
    expect($a->fresh())->toBeNull();

    expect(fn () => $svc->addText($member, $section, 'Nope'))->toThrow(AuthorizationException::class);
    expect(fn () => $svc->rename($member, $b, 'Nope'))->toThrow(AuthorizationException::class);
    expect(fn () => $svc->delete($member, $b))->toThrow(AuthorizationException::class);
    expect(fn () => $svc->addText($admin, $section, str_repeat('x', 61)))->toThrow(ValidationException::class);
});

it('does not let another section\'s admin touch a module', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $module = textModule($section);

    expect(fn () => app(CalendarModules::class)->rename(adminOf($other), $module, 'X'))->toThrow(AuthorizationException::class);
});

it('lets ManageAllMembers holders manage modules', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('ManageAllMembers:PortalSection', 'web'));

    expect(app(CalendarModules::class)->canManage($user, $section))->toBeTrue();
});

it('ignores the owner section and inactive sections when sharing', function () {
    $owner = PortalSection::factory()->create();
    $a = PortalSection::factory()->create();
    $inactive = PortalSection::factory()->create(['is_active' => false]);
    $module = textModule($owner);

    app(CalendarModules::class)->shareWith(adminOf($owner), $module, [$owner->id, $a->id, $inactive->id]);

    expect($module->sharedWith()->pluck('portal_section_id')->all())->toBe([$a->id]);

    app(CalendarModules::class)->shareWith(adminOf($owner), $module, []);
    expect($module->sharedWith()->count())->toBe(0);
});

it('requires a linked, non-past entry and a Portal Admin of the module\'s section to save text', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $admin = adminOf($section);
    $module = textModule($section);
    $svc = app(CalendarModules::class);

    $entry = linkedEntry($section);
    $svc->saveText($admin, $module, $entry, '<p>Hello</p>');
    expect(CalendarText::where('calendar_module_id', $module->id)->value('body'))->toBe('<p>Hello</p>');

    $svc->saveText($admin, $module, $entry, '<p>Again</p>');
    expect(CalendarText::count())->toBe(1);

    expect(fn () => $svc->saveText(adminOf($other), $module, $entry, '<p>x</p>'))->toThrow(AuthorizationException::class);

    $member = User::factory()->create();
    Members::add($section, $member);
    expect(fn () => $svc->saveText($member, $module, $entry, '<p>x</p>'))->toThrow(AuthorizationException::class);

    $unlinked = CalendarEntry::factory()->create(['date' => '2026-03-02']);
    expect(fn () => $svc->saveText($admin, $module, $unlinked, '<p>x</p>'))->toThrow(InvalidArgumentException::class);

    $past = linkedEntry($section, ['date' => '2026-01-01']);
    expect(fn () => $svc->saveText($admin, $module, $past, '<p>x</p>'))->toThrow(InvalidArgumentException::class);

    $rotaModule = CalendarModule::where('portal_section_id', $section->id)->where('kind', 'rota')->first();
    expect(fn () => $svc->saveText($admin, $rotaModule, $entry, '<p>x</p>'))->toThrow(InvalidArgumentException::class);
});

it('deletes the row when the text is blank', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $module = textModule($section);
    $entry = linkedEntry($section);
    $svc = app(CalendarModules::class);

    $svc->saveText($admin, $module, $entry, '<p>Hello</p>');
    $svc->saveText($admin, $module, $entry, '<p> </p>');

    expect(CalendarText::count())->toBe(0);
});

it('drops a section\'s texts when the section is unlinked from the entry', function () {
    $section = PortalSection::factory()->create();
    $keep = PortalSection::factory()->create();
    $entry = linkedEntry($section);
    $entry->sections()->attach($keep->id);
    $m = textModule($section);
    $k = textModule($keep);
    CalendarText::create(['calendar_module_id' => $m->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>a</p>']);
    CalendarText::create(['calendar_module_id' => $k->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>b</p>']);

    $holder = User::factory()->create();
    $holder->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));
    app(CalendarEntries::class)->unlinkSection($holder, $entry, $section);

    expect(CalendarText::pluck('calendar_module_id')->all())->toBe([$k->id]);
});

it('strips script, on* attributes, iframes and javascript links', function () {
    $html = CalendarHtml::clean('<p onclick="x()">Hi<script>alert(1)</script></p><iframe src="https://evil.test"></iframe><a href="javascript:alert(1)">bad</a><img src="x" onerror="y()"><h1>Big</h1>');

    expect($html)->not->toContain('script')->not->toContain('onclick')->not->toContain('iframe')
        ->not->toContain('javascript:')->not->toContain('onerror')->not->toContain('<img')->not->toContain('<h1');
    expect($html)->toContain('Hi')->toContain('bad');
});

it('autolinks bare URLs', function () {
    $html = CalendarHtml::clean('<p>Watch https://youtu.be/abc now</p>');

    expect($html)->toContain('<a href="https://youtu.be/abc"')->toContain('>https://youtu.be/abc</a>');
});

it('gives links target _blank and rel noopener, and keeps only http, https and mailto', function () {
    $html = CalendarHtml::clean('<a href="https://x.test/a" onclick="z()">one</a> <a href="mailto:a@b.test">two</a> <a href="/relative">three</a> <a href="ftp://x.test">four</a>');

    expect($html)->toContain('<a href="https://x.test/a" target="_blank" rel="noopener noreferrer">one</a>')
        ->toContain('href="mailto:a@b.test" target="_blank" rel="noopener noreferrer"')
        ->not->toContain('onclick')->not->toContain('/relative')->not->toContain('ftp:');
    expect(CalendarHtml::clean('   '))->toBeNull()->and(CalendarHtml::clean(null))->toBeNull();
});

it('reads only the published snapshot for the module\'s section', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $entry = linkedEntry($section);
    $entry->sections()->attach($other->id);
    $module = CalendarModule::where('portal_section_id', $section->id)->where('kind', 'rota')->first();

    $published = Rota::factory()->published()->create(['portal_section_id' => $section->id, 'name' => 'Sunday']);
    $draft = Rota::factory()->create(['portal_section_id' => $section->id, 'name' => 'Draft rota']);
    $foreign = Rota::factory()->published()->create(['portal_section_id' => $other->id, 'name' => 'Foreign']);
    $ann = Person::create(['first_name' => 'Ann', 'last_name' => 'Lee']);

    $row = fn (Rota $r, array $x) => RotaPublishedAssignment::create(array_merge([
        'rota_id' => $r->id, 'calendar_entry_id' => $entry->id, 'date' => '2026-03-01', 'label' => 'x', 'role_name' => 'Vocals', 'role_sort' => 1,
    ], $x));
    $row($published, ['person_id' => $ann->id, 'person_name' => 'Old Name']);
    $row($published, ['person_id' => null, 'person_name' => 'Bob Guest']);
    $row($published, ['person_name' => 'Cy Drums', 'role_name' => 'Drums', 'role_sort' => 2]);
    $row($draft, ['person_name' => 'Hidden']);
    $row($foreign, ['person_name' => 'Elsewhere']);

    $data = (new RotaModule)->forEntry($module, $entry);

    expect($data['rotas'])->toHaveCount(1)
        ->and($data['rotas'][0]['name'])->toBe('Sunday')
        ->and($data['rotas'][0]['roles'])->toHaveCount(2)
        ->and($data['rotas'][0]['roles'][0])->toBe(['name' => 'Vocals', 'people' => [
            ['person_id' => $ann->id, 'name' => 'Ann Lee', 'note' => null],
            ['person_id' => null, 'name' => 'Bob Guest', 'note' => null],
        ]])
        ->and($data['rotas'][0]['roles'][1]['people'])->toBe([['person_id' => null, 'name' => 'Cy Drums', 'note' => null]]);

    $empty = linkedEntry($section, ['date' => '2026-03-08']);
    expect((new RotaModule)->forEntry($module, $empty))->toBeNull();
    expect(ModuleTypes::for($module))->toBeInstanceOf(RotaModule::class);
});

it('returns cleaned html from the text module', function () {
    $section = PortalSection::factory()->create();
    $module = textModule($section);
    $entry = linkedEntry($section);
    CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>Hi<script>x</script> https://a.test</p>']);

    $data = (new TextModule)->forEntry($module, $entry);

    expect($data['html'])->not->toContain('script')->toContain('href="https://a.test"');
    expect(ModuleTypes::for($module))->toBeInstanceOf(TextModule::class);
    expect((new TextModule)->forEntry($module, linkedEntry($section, ['date' => '2026-04-01'])))->toBeNull();
});

it('lets ManageAllMembers holders manage modules but not write text', function () {
    $section = PortalSection::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('ManageAllMembers:PortalSection', 'web'));
    $svc = app(CalendarModules::class);

    $module = $svc->addText($user, $section, 'Notes');
    $svc->rename($user, $module, 'Renamed');
    $svc->shareWith($user, $module, [PortalSection::factory()->create()->id]);

    expect(fn () => $svc->saveText($user, $module, linkedEntry($section), '<p>x</p>'))->toThrow(AuthorizationException::class);
});

it('keeps words apart when block tags are removed', function () {
    $html = CalendarHtml::clean('<div>b</div>c<h2>Heading</h2><table><tr><td>t</td></tr></table>');

    expect(strip_tags(str_replace('</p>', ' ', $html)))->toContain('b')->not->toContain('bc')->not->toContain('Headingt');
    expect($html)->not->toContain('<div')->not->toContain('<h2')->not->toContain('<table');
});

it('drops empty links and treats content with no visible text as blank', function () {
    expect(CalendarHtml::clean('<p><a href="https://a.test"></a></p>'))->toBeNull();
    expect(CalendarHtml::clean('<p>Hi <a href="https://a.test"> </a></p>'))->not->toContain('<a');

    $section = PortalSection::factory()->create();
    $module = textModule($section);
    $entry = linkedEntry($section);
    $admin = adminOf($section);
    app(CalendarModules::class)->saveText($admin, $module, $entry, '<p>Hi</p>');
    app(CalendarModules::class)->saveText($admin, $module, $entry, '<a href="https://a.test"></a>');

    expect(CalendarText::count())->toBe(0);
});

it('restores the libxml error setting', function () {
    libxml_use_internal_errors(false);
    CalendarHtml::clean('<p>x</p>');

    expect(libxml_use_internal_errors())->toBeFalse();
});

it('is not fooled by encoded schemes, case, data urls, style or nested links', function () {
    foreach (['&#106;avascript:alert(1)', 'JAVASCRIPT:alert(1)', 'java&#x09;script:alert(1)', 'data:text/html,<b>x</b>'] as $href) {
        $html = CalendarHtml::clean('<p><a href="'.$href.'">click</a></p>');
        expect($html)->not->toContain('href')->toContain('click');
    }

    expect(CalendarHtml::clean('<p style="background:url(javascript:x)">a</p>'))->toBe('<p>a</p>');

    $nested = CalendarHtml::clean('<a href="https://a.test"><a href="https://b.test">x</a></a>');
    expect(substr_count($nested, '<a '))->toBe(substr_count($nested, '</a>'));
    expect(preg_match('~<a [^>]*>[^<]*<a ~', $nested))->toBe(0);

    $linked = CalendarHtml::clean('<p><a href="https://a.test">see https://b.test</a></p>');
    expect(substr_count($linked, '<a '))->toBe(1);
});
