<?php

namespace Tests\Feature\Seeders\PortalDemoSeederTest;

use App\Enums\AvailabilityMode;
use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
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

    expect(PortalSection::pluck('slug')->sort()->values()->all())->toBe(['eg-worship', 'media-and-tech-eg', 'ushers']);
    expect(worship()->members()->count())->toBe(13);
    expect(PortalSection::where('slug', 'media-and-tech-eg')->firstOrFail()->members()->count())->toBe(4);
    expect(PortalSection::where('slug', 'ushers')->firstOrFail()->members()->count())->toBe(3);
    expect(Person::where('first_name', 'James')->exists())->toBeTrue();
    expect(Person::whereDoesntHave('user')->count())->toBeGreaterThan(5);
    expect(Person::whereHas('user')->count())->toBeGreaterThan(5);

    $series = CalendarSeries::pluck('title')->sort()->values()->all();
    expect($series)->toBe(['Band rehearsal', 'Sunday Service']);
    expect(CalendarSeries::where('title', 'Sunday Service')->firstOrFail()->sections()->count())->toBe(3);
    expect(CalendarSeries::where('title', 'Band rehearsal')->firstOrFail()->owner_section_id)->toBe(worship()->id);
    expect(CalendarEntry::where('type', 'holiday')->count())->toBe(1);

    expect(worship()->modules->pluck('name')->all())->toBe(['Rota', 'Setlist', 'Setup']);
    expect(worship()->modules->firstWhere('name', 'Setlist')->sharedWith()->pluck('slug')->all())->toBe(['media-and-tech-eg']);
    expect(PortalSection::where('slug', 'media-and-tech-eg')->firstOrFail()->modules->pluck('name')->all())->toBe(['Rota', 'Preacher']);
    expect(PortalSection::where('slug', 'ushers')->firstOrFail()->modules->pluck('name')->all())->toBe(['Rota']);

    $next = CalendarEntry::where('title', 'Sunday Service')->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))->orderBy('date')->firstOrFail();
    $setlist = CalendarText::where('calendar_entry_id', $next->id)->whereHas('module', fn ($q) => $q->where('name', 'Setlist'))->firstOrFail();
    expect(substr_count($setlist->body, 'https://www.youtube.com/results?search_query='))->toBe(3);
    expect($setlist->body)->toContain('search_query=Revival"', 'search_query=O+come+to+the+altar"', 'search_query=I+speak+Jesus"', '(key: original key)', '(key: D)', '(key: E)');
    expect(strpos($setlist->body, 'Revival'))->toBeLessThan(strpos($setlist->body, 'O come'))->and(strpos($setlist->body, 'O come'))->toBeLessThan(strpos($setlist->body, 'I speak'));

    $sunday = Rota::where('name', 'Sunday Services')->where('portal_section_id', worship()->id)->firstOrFail();
    expect($sunday->status)->toBe(RotaStatus::Published)
        ->and($sunday->roles()->pluck('name')->all())->toBe(['Song Leader', 'Back ups', 'Electric Guitar', 'Drum', 'Bass', 'Acoustic G', 'Piano'])
        ->and($sunday->dates()->count())->toBe(8)
        ->and(PublicShare::where('shareable_id', $sunday->id)->where('kind', 'public_rota')->count())->toBe(1);

    $media = Rota::where('name', 'Sunday Services')->where('portal_section_id', PortalSection::where('slug', 'media-and-tech-eg')->value('id'))->firstOrFail();
    expect($media->status)->toBe(RotaStatus::Draft)->and($media->roles()->pluck('name')->all())->toBe(['Sound', 'Presentation', 'Stream']);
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
    $counts = fn () => collect(['people', 'users', 'portal_sections', 'portal_section_person', 'calendar_series', 'calendar_entries', 'calendar_modules', 'calendar_module_shares', 'calendar_texts', 'rotas', 'rota_roles', 'rota_dates', 'rota_assignments', 'rota_availabilities', 'rota_published_assignments', 'public_shares'])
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
