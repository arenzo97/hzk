<?php

namespace Tests\Feature\Seeders\PortalDemoSeederTest;

use App\Enums\AvailabilityMode;
use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
use App\Models\Page;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
use App\Portal\Calendar\CalendarDirectory;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Database\Seeders\PortalDemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function seedDemo(): User
{
    $admin = User::factory()->create(['email' => 'user1@example.test']);
    (new PortalDemoSeeder)->run();

    return $admin->refresh();
}

function worship(): PortalSection
{
    return PortalSection::where('slug', 'eg-worship')->firstOrFail();
}

test('seeds the sections, people, calendar, modules and rotas', function () {
    seedDemo();

    expect(PortalSection::pluck('slug')->sort()->values()->all())->toBe(['eg-worship', 'kids', 'media-and-tech-eg', 'ushers', 'youth']);
    expect(worship()->members()->count())->toBe(13);
    expect(PortalSection::where('slug', 'media-and-tech-eg')->firstOrFail()->members()->count())->toBe(8);
    expect(PortalSection::where('slug', 'ushers')->firstOrFail()->members()->count())->toBe(8);
    expect(Person::where('first_name', 'James')->exists())->toBeTrue();
    expect(Person::whereDoesntHave('user')->count())->toBeGreaterThan(5);
    expect(Person::whereHas('user')->count())->toBeGreaterThan(5);

    $series = CalendarSeries::pluck('title')->sort()->values()->all();
    expect($series)->toBe(['Band rehearsal', 'Sunday Service', 'Youth night']);
    expect(CalendarSeries::where('title', 'Sunday Service')->firstOrFail()->sections()->count())->toBe(4);
    expect(CalendarSeries::where('title', 'Band rehearsal')->firstOrFail()->owner_section_id)->toBe(worship()->id);
    expect(CalendarEntry::where('type', 'holiday')->count())->toBe(3);

    expect(worship()->modules->pluck('name')->all())->toBe(['Rota', 'Setlist', 'Setup']);
    expect(worship()->modules->firstWhere('name', 'Setlist')->sharedWith()->pluck('slug')->all())->toBe(['media-and-tech-eg']);
    expect(PortalSection::where('slug', 'media-and-tech-eg')->firstOrFail()->modules->pluck('name')->all())->toBe(['Rota', 'Preacher', 'Run sheet']);
    expect(PortalSection::where('slug', 'ushers')->firstOrFail()->modules->pluck('name')->all())->toBe(['Rota']);

    $next = CalendarEntry::where('title', 'Sunday Service')->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))->orderBy('date')->firstOrFail();
    $setlist = CalendarText::where('calendar_entry_id', $next->id)->whereHas('module', fn ($q) => $q->where('name', 'Setlist'))->firstOrFail();
    expect(substr_count($setlist->body, 'https://www.youtube.com/results?search_query='))->toBe(3);
    expect($setlist->body)->toContain('search_query=Revival"', 'search_query=O+come+to+the+altar"', 'search_query=I+speak+Jesus"', '(key: original key)', '(key: D)', '(key: E)');
    expect(strpos($setlist->body, 'Revival'))->toBeLessThan(strpos($setlist->body, 'O come'))->and(strpos($setlist->body, 'O come'))->toBeLessThan(strpos($setlist->body, 'I speak'));

    $sunday = Rota::where('name', 'Sunday Services')->where('portal_section_id', worship()->id)->firstOrFail();
    expect($sunday->status)->toBe(RotaStatus::Published)
        ->and($sunday->roles()->pluck('name')->all())->toBe(['Song Leader', 'Back ups', 'Electric Guitar', 'Drum', 'Bass', 'Acoustic G', 'Piano'])
        ->and($sunday->dates()->count())->toBe(16)
        ->and(PublicShare::where('shareable_id', $sunday->id)->where('kind', 'public_rota')->count())->toBe(1);

    $media = Rota::where('name', 'Sunday Services')->where('portal_section_id', PortalSection::where('slug', 'media-and-tech-eg')->value('id'))->firstOrFail();
    expect($media->status)->toBe(RotaStatus::Published)->and($media->roles()->pluck('name')->all())->toBe(['Sound', 'Presentation', 'Stream', 'Camera']);
    expect(RotaAvailability::whereIn('rota_date_id', $media->dates()->pluck('id'))->exists())->toBeTrue();

    $special = Rota::where('name', 'Special events')->firstOrFail();
    expect($special->status)->toBe(RotaStatus::Draft)->and($special->dates()->count())->toBe(0)
        ->and($special->roles()->pluck('name')->all())->toBe(['Worship lead', 'Backup', 'Keyboard', 'Guitar']);

    $door = Rota::where('name', 'Door team')->firstOrFail();
    expect($door->availability_mode)->toBe(AvailabilityMode::UnavailableOnly)->and($door->availability_open)->toBeTrue();
    expect(RotaAvailability::whereIn('rota_date_id', $door->dates()->pluck('id'))->where('status', 'unavailable')->exists())->toBeTrue();
});

test('every seeded email ends in @example.test', function () {
    seedDemo();

    $emails = Person::whereNotNull('email')->pluck('email')->merge(User::pluck('email'));

    expect($emails->count())->toBeGreaterThan(8);
    expect($emails->reject(fn ($e) => str_ends_with($e, '@example.test'))->all())->toBe([]);
});

test('sends no mail or notifications', function () {
    Notification::fake();
    Mail::fake();

    seedDemo();

    Notification::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

test('running twice does not duplicate', function () {
    seedDemo();
    $counts = fn () => collect(['people', 'users', 'portal_sections', 'portal_section_person', 'calendar_series', 'calendar_entries', 'calendar_modules', 'calendar_module_shares', 'calendar_texts', 'rotas', 'rota_roles', 'rota_dates', 'rota_assignments', 'rota_availabilities', 'rota_published_assignments', 'public_shares', 'calendar_entry_section', 'calendar_series_section'])
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    $before = $counts();

    (new PortalDemoSeeder)->run();

    expect($counts())->toBe($before);
});

test('refuses in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new PortalDemoSeeder)->run())->toThrow(\RuntimeException::class);
    expect(PortalSection::count())->toBe(0);
});

test('the published Worship rota shows Joseph and Mary on Bass and James\'s note on the calendar module', function () {
    $admin = seedDemo();
    $next = CalendarEntry::where('title', 'Sunday Service')->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))->orderBy('date')->firstOrFail();

    $snapshot = RotaPublishedAssignment::where('calendar_entry_id', $next->id)->where('role_name', 'Bass')->pluck('person_name')->sort()->values()->all();
    expect($snapshot)->toBe(['Joseph Smith', 'Mary Jones']);
    expect(RotaAssignment::whereHas('date', fn ($q) => $q->where('calendar_entry_id', $next->id))->whereNotNull('note')->count())->toBe(2);

    $modules = app(CalendarDirectory::class)->modulesFor($admin, worship(), $next);
    $rota = collect($modules)->firstWhere('module.name', 'Rota');
    $roles = collect($rota['data']['rotas'][0]['roles'])->keyBy('name');

    expect(collect($roles['Bass']['people'])->pluck('name')->all())->toBe(['Joseph Smith', 'Mary Jones']);
    expect($roles['Acoustic G']['people'][0])->toMatchArray(['name' => 'James Brown', 'note' => 'support back up']);

    $lineup = $roles->map(fn ($r) => collect($r['people'])->map(fn ($p) => $p['note'] ? "{$p['name']} ({$p['note']})" : $p['name'])->all())->all();
    expect($lineup)->toBe([
        'Song Leader' => ['Jane Taylor'],
        'Back ups' => ['Louis Walker', 'Stephen Wright', 'John Hall'],
        'Electric Guitar' => ['Bob Green'],
        'Drum' => ['Kevin Baker'],
        'Bass' => ['Joseph Smith', 'Mary Jones'],
        'Acoustic G' => ['James Brown (support back up)'],
        'Piano' => ['Peter Clarke', 'Matthew Lewis', 'Henry Young (supervising keys)'],
    ]);
});

function sectionBySlug(string $slug): PortalSection
{
    return PortalSection::where('slug', $slug)->firstOrFail();
}

test('seeds Youth and Kids with members, an account-holding admin and tags', function () {
    seedDemo();

    foreach (['youth', 'kids'] as $slug) {
        $section = sectionBySlug($slug);
        expect($section->members()->count())->toBeBetween(6, 8);
        expect($section->members()->wherePivot('role', 'admin')->whereHas('user')->count())->toBe(1);
        expect($section->members()->whereDoesntHave('user')->count())->toBeGreaterThan(0);
        expect($section->members()->whereNull('email')->count())->toBeGreaterThan(0);
        expect($section->members->filter(fn ($m) => $m->pivot->tags !== [])->count())->toBeGreaterThan(0);
    }
});

test('seeds past Sundays with published Worship rows, and a Setlist on every Sunday', function () {
    seedDemo();
    $today = PortalTime::today()->format('Y-m-d');

    $sundays = CalendarEntry::where('title', 'Sunday Service')->orderBy('date')->get();
    expect($sundays->where('date', '<', $today)->count())->toBe(8);
    expect($sundays->count())->toBeGreaterThan(50);

    $worshipRota = Rota::where('name', 'Sunday Services')->where('portal_section_id', worship()->id)->firstOrFail();
    $past = $sundays->filter(fn ($e) => $e->date->format('Y-m-d') < $today);
    expect(RotaPublishedAssignment::where('rota_id', $worshipRota->id)->whereIn('calendar_entry_id', $past->pluck('id'))->distinct('calendar_entry_id')->count('calendar_entry_id'))->toBe(8);
    expect($worshipRota->dates()->count())->toBe(16);

    $withSetlist = CalendarText::whereHas('module', fn ($q) => $q->where('name', 'Setlist'))->pluck('calendar_entry_id');
    expect($sundays->pluck('id')->diff($withSetlist)->all())->toBe([]);

    $kids = sectionBySlug('kids');
    expect($sundays->every(fn ($e) => $e->sections()->whereKey($kids->id)->exists()))->toBeTrue();
});

test('seeds Youth nights, central events and holidays', function () {
    seedDemo();
    $today = PortalTime::today();

    $night = CalendarSeries::where('title', 'Youth night')->firstOrFail();
    expect($night->owner_section_id)->toBe(sectionBySlug('youth')->id)->and($night->venue)->toBe('Youth room');
    expect($night->rule['weekday'])->toBe(5);
    expect(CalendarEntry::where('title', 'Youth night')->whereDate('date', '>=', $today->format('Y-m-d'))->count())->toBeGreaterThan(40);

    $limit = $today->addMonths(3)->format('Y-m-d');
    $events = CalendarEntry::whereNull('calendar_series_id')->whereNull('owner_section_id')->where('type', 'event')->get();
    expect($events)->toHaveCount(3);

    foreach ($events as $event) {
        expect($event->date->format('Y-m-d'))->toBeGreaterThanOrEqual($today->format('Y-m-d'))->toBeLessThanOrEqual($limit);
        expect($event->venue)->not->toBeNull()->and($event->starts_at)->not->toBeNull();
        expect($event->sections()->count())->toBeBetween(2, 3);
    }

    $holidays = CalendarEntry::where('type', 'holiday')->pluck('title')->all();
    expect($holidays)->toContain('Christmas Day', 'Boxing Day', "New Year's Day");
});

test('Run sheet is shared with Worship, Preacher is not', function () {
    $admin = seedDemo();
    $next = CalendarEntry::where('title', 'Sunday Service')->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))->orderBy('date')->firstOrFail();

    $names = collect(app(CalendarDirectory::class)->modulesFor($admin, worship(), $next))->pluck('module.name')->all();

    expect($names)->toContain('Run sheet', 'Setlist', 'Setup')->not->toContain('Preacher');

    $preachers = CalendarText::whereHas('module', fn ($q) => $q->where('name', 'Preacher'))->count();
    expect($preachers)->toBe(CalendarEntry::where('title', 'Sunday Service')->count());
    expect(CalendarText::whereHas('module', fn ($q) => $q->where('name', 'Run sheet'))->count())->toBe(4);
    expect(CalendarText::whereHas('module', fn ($q) => $q->where('name', 'Notes'))->count())->toBeGreaterThan(0);
    expect(CalendarText::whereHas('module', fn ($q) => $q->where('name', 'Setup'))->count())->toBeGreaterThan(2);
});

test('seeds the Media, Ushers, Youth and Kids rotas', function () {
    seedDemo();
    $today = PortalTime::today()->format('Y-m-d');
    $rota = fn (string $slug, string $name) => Rota::where('name', $name)->where('portal_section_id', sectionBySlug($slug)->id)->firstOrFail();

    $media = $rota('media-and-tech-eg', 'Sunday Services');
    expect($media->dates()->count())->toBe(12);
    expect(RotaPublishedAssignment::where('rota_id', $media->id)->where('date', '<', $today)->exists())->toBeTrue();

    $door = $rota('ushers', 'Door team');
    expect($door->status)->toBe(RotaStatus::Published)->and($door->availability_mode)->toBe(AvailabilityMode::UnavailableOnly);
    expect(RotaPublishedAssignment::where('rota_id', $door->id)->distinct('calendar_entry_id')->count('calendar_entry_id'))->toBe(4);

    $youth = $rota('youth', 'Youth night team');
    expect($youth->status)->toBe(RotaStatus::Published)->and($youth->roles()->pluck('name')->all())->toBe(['Leader', 'Games', 'Tuck shop']);
    expect($youth->dates()->count())->toBe(6);
    expect(PublicShare::where('shareable_id', $youth->id)->where('shareable_type', $youth->getMorphClass())->where('kind', 'public_rota')->count())->toBe(1);

    $kids = $rota('kids', 'Kids church');
    expect($kids->status)->toBe(RotaStatus::Draft)->and($kids->availability_open)->toBeTrue();
    expect($kids->roles()->pluck('name')->all())->toBe(['Lead', 'Helper', 'Register']);
    expect(RotaAvailability::whereIn('rota_date_id', $kids->dates()->pluck('id'))->where('source', 'public_link')->exists())->toBeTrue();
});

test('published snapshots match the assignments', function () {
    seedDemo();

    foreach (Rota::where('status', 'published')->get() as $rota) {
        $assignments = RotaAssignment::whereHas('date', fn ($q) => $q->where('rota_id', $rota->id))->count();
        expect(RotaPublishedAssignment::where('rota_id', $rota->id)->count())->toBe($assignments);
    }

    $row = RotaPublishedAssignment::whereNotNull('note')->first();
    $assignment = RotaAssignment::where('person_id', $row->person_id)->where('rota_role_id', $row->rota_role_id)->where('rota_date_id', $row->rota_date_id)->firstOrFail();
    expect($assignment->note)->toBe($row->note);
    expect($row->label)->toBe(CalendarEntry::find($row->calendar_entry_id)->title);
    expect($row->person_name)->toBe(Person::find($row->person_id)->name);
});

test('links the socials page to EG Worship once, however often it is seeded', function () {
    $page = Page::factory()->create(['slug' => 'socials']);

    seedDemo();
    (new PortalDemoSeeder)->run();

    expect(DB::table('portal_section_page')->count())->toBe(1);
    $linked = worship()->pages()->get();
    expect($linked->pluck('id')->all())->toBe([$page->id]);
    expect($linked->first()->pivot->sort)->toBe(1);
});

test('seeds without the socials page and links nothing', function () {
    seedDemo();

    expect(DB::table('portal_section_page')->count())->toBe(0);
});
