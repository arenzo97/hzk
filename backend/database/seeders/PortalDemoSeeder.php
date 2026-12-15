<?php

namespace Database\Seeders;

use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
use App\Models\Page;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarHtml;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\People\People;
use App\Portal\PortalTime;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Opt-in demo data for a development portal: sections, people, calendar, modules and rotas.
 * Every email is a fake @example.test address and nothing is sent: rows are written directly,
 * with no invites, publishing or notifications. Safe to run again.
 *
 * Run with: php artisan db:seed --class=PortalDemoSeeder
 */
class PortalDemoSeeder extends Seeder
{
    private const SONGS = [
        ['Revival', 'original key'], ['O come to the altar', 'D'], ['I speak Jesus', 'E'], ['Great are you Lord', 'G'],
        ['Goodness of God', 'A'], ['What a beautiful name', 'D'], ['Build my life', 'C'], ['Way maker', 'E'],
        ['Cornerstone', 'G'], ['Amazing grace', 'D'], ['Tell the world', 'B'], ['Living hope', 'A'],
    ];

    private const PREACHERS = ['Guest speaker', 'Sermon series: Week %d', 'Visiting pastor', 'Sermon series: Week %d', 'Guest speaker', 'Sermon series: Week %d'];

    private const SETUPS = [
        'In-ears for vocals; acoustic DI on channel 4.',
        'Two acoustic guitars today: share the DI box.',
        'Pad under the prayer time; drums behind the screen.',
    ];

    /** @var array<string, PortalSection> */
    private array $sections = [];

    /** @var array<string, Person> */
    private array $people = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The portal demo seeder never runs in production.');
        }

        Notification::fake();
        Mail::fake();

        DB::transaction(function (): void {
            $this->seedSections();
            $this->seedPages();
            $this->seedPeople();
            $this->seedCalendar();
            $this->seedModules();
            (new PortalDemoRotas($this->sections, $this->people))->seed();
        });
    }

    private function seedSections(): void
    {
        $defs = [
            ['EG Worship', 'eg-worship', 'heroicon-o-musical-note', 1, 'The band and singers for Sunday services and special events.'],
            ['Media and Tech EG', 'media-and-tech-eg', 'heroicon-o-computer-desktop', 2, 'Sound, slides and the live stream.'],
            ['Ushers', 'ushers', 'heroicon-o-hand-raised', 3, 'Welcoming and looking after people on Sundays.'],
            ['Youth', 'youth', 'heroicon-o-bolt', 4, 'Friday youth nights and youth events.'],
            ['Kids', 'kids', 'heroicon-o-face-smile', 5, 'Kids church and activities for children.'],
        ];

        foreach ($defs as [$name, $slug, $icon, $sort, $description]) {
            $this->sections[$slug] = PortalSection::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'icon' => $icon, 'sort' => $sort, 'description' => $description, 'is_active' => true],
            );
        }
    }

    private function seedPages(): void
    {
        $page = Page::query()->where('slug', 'socials')->first();

        if ($page) {
            $this->sections['eg-worship']->pages()->syncWithoutDetaching([$page->getKey() => ['sort' => 1]]);
        }
    }

    private function seedPeople(): void
    {
        $people = app(People::class);
        $admin = User::query()->orderBy('id')->first();

        if ($admin !== null) {
            $adminPerson = $people->forUser($admin);
            $this->join('eg-worship', $adminPerson, PortalRole::Admin, ['guitarist', 'keyboardist']);
            $this->join('media-and-tech-eg', $adminPerson, PortalRole::Admin, []);
        }

        // [first, last, section, tags, account | email | none, role (member by default)]
        $members = [
            ['Jane', 'Taylor', 'eg-worship', ['vocal'], 'account'],
            ['Louis', 'Walker', 'eg-worship', [], 'account'],
            ['Stephen', 'Wright', 'eg-worship', [], 'email'],
            ['John', 'Hall', 'eg-worship', ['vocal'], 'email'],
            ['Bob', 'Green', 'eg-worship', ['guitarist'], 'account'],
            ['Kevin', 'Baker', 'eg-worship', ['drummer'], 'none'],
            ['Joseph', 'Smith', 'eg-worship', ['bassist'], 'account'],
            ['Mary', 'Jones', 'eg-worship', ['bassist'], 'none'],
            ['James', 'Brown', 'eg-worship', ['guitarist', 'vocal'], 'account'],
            ['Peter', 'Clarke', 'eg-worship', ['keyboardist'], 'account'],
            ['Matthew', 'Lewis', 'eg-worship', ['keyboardist'], 'email'],
            ['Henry', 'Young', 'eg-worship', ['keyboardist'], 'none'],
            ['Grace', 'Adams', 'media-and-tech-eg', ['sound'], 'account'],
            ['Daniel', 'Moore', 'media-and-tech-eg', ['slides'], 'email'],
            ['Ruth', 'King', 'media-and-tech-eg', ['stream'], 'none'],
            ['Naomi', 'Fox', 'media-and-tech-eg', ['sound'], 'account'],
            ['Isaac', 'Bell', 'media-and-tech-eg', ['camera'], 'email'],
            ['Leah', 'Ward', 'media-and-tech-eg', ['slides'], 'none'],
            ['Caleb', 'Price', 'media-and-tech-eg', ['stream', 'camera'], 'account'],
            ['Samuel', 'Wood', 'ushers', [], 'account'],
            ['Esther', 'Hughes', 'ushers', [], 'email'],
            ['Paul', 'Reed', 'ushers', [], 'none'],
            ['Tobias', 'Hill', 'ushers', [], 'account'],
            ['Miriam', 'Cole', 'ushers', [], 'email'],
            ['Aaron', 'Stone', 'ushers', [], 'none'],
            ['Lydia', 'Grant', 'ushers', [], 'email'],
            ['Gideon', 'Pike', 'ushers', [], 'none'],
            ['Noah', 'Fisher', 'youth', ['leader'], 'account', PortalRole::Admin],
            ['Zoe', 'Marsh', 'youth', ['leader'], 'account'],
            ['Eli', 'Thorne', 'youth', ['games'], 'email'],
            ['Maya', 'Lowe', 'youth', [], 'none'],
            ['Jonah', 'Briggs', 'youth', ['games'], 'none'],
            ['Tessa', 'Rowe', 'youth', [], 'email'],
            ['Owen', 'Dale', 'youth', ['games'], 'account'],
            ['Hannah', 'Webb', 'kids', ['lead'], 'account', PortalRole::Admin],
            ['Ben', 'Carter', 'kids', ['lead', 'helper'], 'account'],
            ['Ivy', 'Mills', 'kids', ['helper'], 'email'],
            ['Josh', 'Nolan', 'kids', ['helper'], 'none'],
            ['Rosa', 'Vale', 'kids', ['register'], 'none'],
            ['Tim', 'Ashby', 'kids', [], 'email'],
            ['Abby', 'Frost', 'kids', ['helper'], 'account'],
            ['Leo', 'Hart', 'kids', [], 'none'],
        ];

        foreach ($members as $member) {
            [$first, $last, $slug, $tags, $kind] = $member;
            $role = $member[5] ?? PortalRole::Member;
            $email = strtolower("{$first}.{$last}").'@example.test';
            $person = Person::query()->whereRaw('lower(email) = ?', [$email])->first()
                ?? Person::query()->where(['first_name' => $first, 'last_name' => $last])->first()
                ?? Person::create(['first_name' => $first, 'last_name' => $last, 'email' => $kind === 'none' ? null : $email]);

            if ($kind === 'account' && ! $person->hasAccount() && ! User::query()->where('email', $email)->exists()) {
                $user = User::create(['first_name' => $first, 'last_name' => $last, 'email' => $email]);
                $user->forceFill(['person_id' => $person->getKey()])->save();
            }

            $this->people[$first] = $person;
            $this->join($slug, $person, $role, $tags);
        }
    }

    /** @param  list<string>  $tags */
    private function join(string $slug, Person $person, PortalRole $role, array $tags): void
    {
        $section = $this->sections[$slug];

        if (! $section->members()->whereKey($person->getKey())->exists()) {
            $section->members()->attach($person, ['role' => $role->value, 'tags' => $tags]);
        }
    }

    private function seedCalendar(): void
    {
        $this->seedSeries();
        $this->seedEvents();
        $this->seedHolidays();
    }

    private function seedSeries(): void
    {
        $teams = fn (string ...$slugs): array => array_map(fn (string $slug): int => $this->sections[$slug]->getKey(), $slugs);

        $this->series('Sunday Service', null, 'Main hall', '10:30:00', '12:30:00', 7, $teams('eg-worship', 'media-and-tech-eg', 'ushers', 'kids'), 8);
        $this->series('Band rehearsal', $this->sections['eg-worship'], 'Main hall', '19:30:00', '21:00:00', 4, $teams('eg-worship'), 0);
        $this->series('Youth night', $this->sections['youth'], 'Youth room', '19:00:00', '21:00:00', 5, $teams('youth'), 0);
    }

    /**
     * A weekly series (ISO weekday) that also has $weeksBack past entries, so history shows.
     *
     * @param  list<int>  $sectionIds
     */
    private function series(string $title, ?PortalSection $owner, string $venue, string $from, string $to, int $weekday, array $sectionIds, int $weeksBack): CalendarSeries
    {
        $first = PortalTime::today();

        while ($first->dayOfWeekIso !== $weekday) {
            $first = $first->addDay();
        }

        $start = $first->subWeeks($weeksBack);
        $series = CalendarSeries::query()->firstOrCreate(
            ['title' => $title, 'owner_section_id' => $owner?->getKey()],
            ['venue' => $venue, 'starts_at' => $from, 'ends_at' => $to, 'rule' => ['freq' => 'weekly', 'weekday' => $weekday, 'interval' => 1], 'starts_on' => $start->format('Y-m-d')],
        );

        if ($series->starts_on->format('Y-m-d') > $start->format('Y-m-d')) {
            $series->update(['starts_on' => $start->format('Y-m-d')]);
        }

        $series->sections()->syncWithoutDetaching($sectionIds);

        for ($week = $weeksBack; $week >= 1; $week--) {
            $date = $first->subWeeks($week)->format('Y-m-d');

            if (! $series->entries()->whereDate('date', $date)->exists()) {
                $entry = $series->entries()->create([
                    'type' => CalendarEntryType::Event, 'date' => $date, 'starts_at' => $from, 'ends_at' => $to,
                    'title' => $title, 'venue' => $venue, 'owner_section_id' => $owner?->getKey(),
                ]);
                $entry->sections()->sync($sectionIds);
            }
        }

        app(CalendarSeriesService::class)->extend($series);

        return $series;
    }

    private function seedEvents(): void
    {
        $today = PortalTime::today();
        $events = [
            ['Christmas carol service', $today->addDays(10), '18:00:00', '19:30:00', 'Main hall', ['eg-worship', 'media-and-tech-eg', 'ushers']],
            ['Prayer and worship night', $today->addWeeks(5), '19:00:00', '21:00:00', 'Main hall', ['eg-worship', 'media-and-tech-eg']],
            ['Church family lunch', $today->addWeeks(9), '12:30:00', '14:30:00', 'Fellowship hall', ['ushers', 'kids', 'media-and-tech-eg']],
        ];

        foreach ($events as [$title, $date, $from, $to, $venue, $slugs]) {
            $entry = CalendarEntry::query()->firstOrCreate(
                ['title' => $title, 'calendar_series_id' => null, 'owner_section_id' => null, 'type' => CalendarEntryType::Event],
                ['date' => $date->format('Y-m-d'), 'starts_at' => $from, 'ends_at' => $to, 'venue' => $venue],
            );
            $entry->sections()->syncWithoutDetaching(array_map(fn (string $slug): int => $this->sections[$slug]->getKey(), $slugs));
        }
    }

    /** Christmas and New Year if they fall in the next 3 months, generic bank holidays for the rest. */
    private function seedHolidays(): void
    {
        $today = PortalTime::today();
        $limit = $today->addMonthsNoOverflow(3);
        $holidays = [];

        foreach ([$today->year, $today->year + 1] as $year) {
            foreach ([['Christmas Day', "{$year}-12-25"], ['Boxing Day', "{$year}-12-26"], ["New Year's Day", "{$year}-01-01"]] as [$title, $date]) {
                if ($date >= $today->format('Y-m-d') && $date <= $limit->format('Y-m-d')) {
                    $holidays[] = [$title, $date];
                }
            }
        }

        foreach ([3, 6, 9] as $weeks) {
            if (count($holidays) < 3) {
                $holidays[] = ['Bank holiday', $today->addWeeks($weeks)->format('Y-m-d')];
            }
        }

        foreach ($holidays as [$title, $date]) {
            if (! CalendarEntry::query()->where('type', CalendarEntryType::Holiday->value)->where('title', $title)->whereDate('date', $date)->exists()) {
                CalendarEntry::create(['type' => CalendarEntryType::Holiday, 'title' => $title, 'date' => $date]);
            }
        }
    }

    private function seedModules(): void
    {
        $worship = $this->sections['eg-worship'];
        $media = $this->sections['media-and-tech-eg'];

        $setlist = $this->textModule($worship, 'Setlist', 1);
        $setlist->sharedWith()->syncWithoutDetaching([$media->getKey()]);
        $setup = $this->textModule($worship, 'Setup', 2);
        $preacher = $this->textModule($media, 'Preacher', 1);
        $runSheet = $this->textModule($media, 'Run sheet', 2);
        $runSheet->sharedWith()->syncWithoutDetaching([$worship->getKey()]);
        $notes = $this->textModule($this->sections['youth'], 'Notes', 1);
        $notes->sharedWith()->syncWithoutDetaching([$this->sections['kids']->getKey()]);

        $this->sundayTexts($setlist, $setup, $preacher, $runSheet);
        $this->youthNotes($notes);
    }

    private function sundayTexts(CalendarModule $setlist, CalendarModule $setup, CalendarModule $preacher, CalendarModule $runSheet): void
    {
        $today = PortalTime::today()->format('Y-m-d');
        $sundays = $this->entriesTitled('Sunday Service')->values();
        $nextIndex = $sundays->search(fn (CalendarEntry $e): bool => $e->date->format('Y-m-d') >= $today);
        $first = $nextIndex === false ? 0 : $nextIndex;
        $lastDated = $nextIndex === false ? PHP_INT_MAX : $nextIndex + 8;

        foreach ($sundays as $i => $entry) {
            $relative = $i - $first;

            if ($relative === 0) {
                $this->text($setlist, $entry, $this->songList([['Revival', 'original key'], ['O come to the altar', 'D'], ['I speak Jesus', 'E']]));
                $this->text($preacher, $entry, '<p>Guest speaker: details to follow.</p>');
            } else {
                $this->text($setlist, $entry, $this->songList($this->songsFor($i)));
                $this->text($preacher, $entry, '<p>'.sprintf(self::PREACHERS[$i % count(self::PREACHERS)], $i % 6 + 1).'</p>');
            }

            if ($relative >= -8 && $i < $lastDated && $relative % 3 === 0) {
                $this->text($setup, $entry, '<p>'.self::SETUPS[intdiv($relative + 9, 3) % count(self::SETUPS)].'</p>');
            }

            if ($relative >= 0 && $relative < 4) {
                $this->text($runSheet, $entry, '<ol><li>10:15 Sound check and prayer</li><li>10:30 Welcome and worship</li><li>11:00 Kids move out</li><li>11:10 Message'.($relative === 0 ? ' (guest speaker)' : '').'</li><li>12:00 Closing song and notices</li></ol>');
            }
        }

        foreach ($this->entriesTitled('Band rehearsal')->filter(fn (CalendarEntry $e): bool => $e->date->format('Y-m-d') >= $today)->take(4)->values() as $i => $entry) {
            $this->text($setup, $entry, '<p>'.self::SETUPS[$i % count(self::SETUPS)].'</p>');
        }
    }

    private function youthNotes(CalendarModule $notes): void
    {
        $today = PortalTime::today()->format('Y-m-d');
        $lines = ['Bring a friend and a snack to share.', 'Games night: wear clothes that can get messy.', 'Short talk, then small groups.', 'Film night: vote for the film at the door.'];

        foreach ($this->entriesTitled('Youth night')->filter(fn (CalendarEntry $e): bool => $e->date->format('Y-m-d') >= $today)->take(8)->values() as $i => $entry) {
            if ($i % 2 === 0) {
                $this->text($notes, $entry, '<p>'.$lines[intdiv($i, 2) % count($lines)].'</p>');
            }
        }
    }

    /** @return Collection<int, CalendarEntry> */
    private function entriesTitled(string $title): Collection
    {
        return CalendarEntry::query()->where('title', $title)->orderBy('date')->orderBy('id')->get();
    }

    /** @return list<array{0: string, 1: string}> */
    private function songsFor(int $i): array
    {
        $count = 3 + $i % 2;
        $songs = [];

        for ($k = 0; $k < $count; $k++) {
            $songs[] = self::SONGS[($i * 3 + $k) % count(self::SONGS)];
        }

        return $songs;
    }

    /** @param  list<array{0: string, 1: string}>  $songs */
    private function songList(array $songs): string
    {
        $items = collect($songs)->map(fn (array $s): string => '<li><a href="https://www.youtube.com/results?search_query='.urlencode($s[0]).'">'.e($s[0]).'</a> (key: '.$s[1].')</li>')->implode('');

        return '<ul>'.$items.'</ul>';
    }

    private function textModule(PortalSection $section, string $name, int $sort): CalendarModule
    {
        return CalendarModule::query()->firstOrCreate(
            ['portal_section_id' => $section->getKey(), 'name' => $name],
            ['kind' => CalendarModuleKind::Text, 'sort' => $sort],
        );
    }

    private function text(CalendarModule $module, CalendarEntry $entry, string $html): void
    {
        CalendarText::query()->firstOrCreate(
            ['calendar_module_id' => $module->getKey(), 'calendar_entry_id' => $entry->getKey()],
            ['body' => CalendarHtml::clean($html)],
        );
    }
}
