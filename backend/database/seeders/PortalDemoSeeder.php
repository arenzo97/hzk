<?php

namespace Database\Seeders;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\Calendar\CalendarHtml;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\People\People;
use App\Portal\PortalTime;
use App\Portal\Shares\PublicShares;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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
    private const SUNDAY_ROLES = [
        ['Song Leader', ['vocal']],
        ['Back ups', ['vocal']],
        ['Electric Guitar', ['guitarist']],
        ['Drum', ['drummer']],
        ['Bass', ['bassist']],
        ['Acoustic G', ['guitarist']],
        ['Piano', ['keyboardist']],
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
            $this->seedPeople();
            $this->seedCalendar();
            $this->seedModules();
            $this->seedRotas();
        });
    }

    private function seedSections(): void
    {
        $defs = [
            ['EG Worship', 'eg-worship', 'heroicon-o-musical-note', 1, 'The band and singers for Sunday services and special events.'],
            ['Media and Tech EG', 'media-and-tech-eg', 'heroicon-o-computer-desktop', 2, 'Sound, slides and the live stream.'],
            ['Ushers', 'ushers', 'heroicon-o-hand-raised', 3, 'Welcoming and looking after people on Sundays.'],
        ];

        foreach ($defs as [$name, $slug, $icon, $sort, $description]) {
            $this->sections[$slug] = PortalSection::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'icon' => $icon, 'sort' => $sort, 'description' => $description, 'is_active' => true],
            );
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

        // [first, last, section, tags, account (true), email without account (true), role]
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
            ['Samuel', 'Wood', 'ushers', [], 'account'],
            ['Esther', 'Hughes', 'ushers', [], 'email'],
            ['Paul', 'Reed', 'ushers', [], 'none'],
        ];

        foreach ($members as [$first, $last, $slug, $tags, $kind]) {
            $email = strtolower("{$first}.{$last}").'@example.test';
            $person = Person::query()->whereRaw('lower(email) = ?', [$email])->first()
                ?? Person::query()->where(['first_name' => $first, 'last_name' => $last])->first()
                ?? Person::create(['first_name' => $first, 'last_name' => $last, 'email' => $kind === 'none' ? null : $email]);

            if ($kind === 'account' && ! $person->hasAccount() && ! User::query()->where('email', $email)->exists()) {
                $user = User::create(['first_name' => $first, 'last_name' => $last, 'email' => $email]);
                $user->forceFill(['person_id' => $person->getKey()])->save();
            }

            $this->people[$first] = $person;
            $this->join($slug, $person, PortalRole::Member, $tags);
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
        $service = app(CalendarSeriesService::class);
        $today = PortalTime::today();
        $all = collect($this->sections)->map->getKey()->values()->all();

        $service_series = CalendarSeries::query()->firstOrCreate(
            ['title' => 'Sunday Service', 'owner_section_id' => null],
            ['venue' => 'Main hall', 'starts_at' => '10:30:00', 'ends_at' => '12:30:00', 'rule' => ['freq' => 'weekly', 'weekday' => 7, 'interval' => 1], 'starts_on' => $today->format('Y-m-d')],
        );
        $service_series->sections()->syncWithoutDetaching($all);
        $service->extend($service_series);

        $worship = $this->sections['eg-worship'];
        $rehearsal = CalendarSeries::query()->firstOrCreate(
            ['title' => 'Band rehearsal', 'owner_section_id' => $worship->getKey()],
            ['venue' => 'Main hall', 'starts_at' => '19:30:00', 'ends_at' => '21:00:00', 'rule' => ['freq' => 'weekly', 'weekday' => 4, 'interval' => 1], 'starts_on' => $today->format('Y-m-d')],
        );
        $rehearsal->sections()->syncWithoutDetaching([$worship->getKey()]);
        $service->extend($rehearsal);

        $holiday = $today->addWeeks(3)->format('Y-m-d');

        if (! CalendarEntry::query()->where('type', CalendarEntryType::Holiday->value)->where('title', 'Bank holiday')->whereDate('date', $holiday)->exists()) {
            CalendarEntry::create(['type' => CalendarEntryType::Holiday, 'title' => 'Bank holiday', 'date' => $holiday]);
        }
    }

    private function seedModules(): void
    {
        $worship = $this->sections['eg-worship'];
        $media = $this->sections['media-and-tech-eg'];

        $setlist = $this->textModule($worship, 'Setlist', 1);
        $setlist->sharedWith()->syncWithoutDetaching([$media->getKey()]);
        $this->textModule($worship, 'Setup', 2);
        $preacher = $this->textModule($media, 'Preacher', 1);

        $next = $this->nextSundays(1)->first();

        if ($next === null) {
            return;
        }

        $songs = [['Revival', 'original key'], ['O come to the altar', 'D'], ['I speak Jesus', 'E']];
        $items = collect($songs)->map(fn (array $s): string => '<li><a href="https://www.youtube.com/results?search_query='.urlencode($s[0]).'">'.e($s[0]).'</a> (key: '.$s[1].')</li>')->implode('');

        $this->text($setlist, $next, '<ul>'.$items.'</ul>');
        $this->text($preacher, $next, '<p>Guest speaker: details to follow.</p>');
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

    /** @return Collection<int, CalendarEntry> */
    private function nextSundays(int $count)
    {
        return CalendarEntry::query()
            ->where('title', 'Sunday Service')
            ->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))
            ->orderBy('date')->orderBy('id')
            ->limit($count)->get();
    }

    private function seedRotas(): void
    {
        $sundays = $this->nextSundays(8);
        $worship = $this->sections['eg-worship'];
        $media = $this->sections['media-and-tech-eg'];
        $ushers = $this->sections['ushers'];

        $this->worshipRota($worship, $sundays);
        $this->mediaRota($media, $sundays);
        $this->specialEvents($worship);
        $this->doorTeam($ushers, $sundays);
    }

    /**
     * @param  list<array{0: string, 1: list<string>}>|array<int, array>  $roles
     * @return Rota|null null when the rota already exists, so a second run adds nothing
     */
    private function newRota(PortalSection $section, string $name, array $attributes, array $roles, $entries): ?Rota
    {
        if (Rota::query()->where(['portal_section_id' => $section->getKey(), 'name' => $name])->exists()) {
            return null;
        }

        $rota = Rota::create(['portal_section_id' => $section->getKey(), 'name' => $name] + $attributes);

        foreach ($roles as $i => [$roleName, $tags]) {
            RotaRole::create(['rota_id' => $rota->getKey(), 'name' => $roleName, 'suggested_tags' => $tags, 'sort' => $i + 1]);
        }

        foreach ($entries as $entry) {
            RotaDate::create(['rota_id' => $rota->getKey(), 'calendar_entry_id' => $entry->getKey()]);
        }

        return $rota;
    }

    private function worshipRota(PortalSection $section, $sundays): void
    {
        $now = now();
        $rota = $this->newRota($section, 'Sunday Services', [
            'status' => RotaStatus::Published,
            'availability_open' => true,
            'availability_requested_at' => $now,
            'published_at' => $now,
            'changes_published_at' => $now,
            'announcement' => "Venue: Main hall\nSet up time: 09:30",
            'published_announcement' => "Venue: Main hall\nSet up time: 09:30",
        ], self::SUNDAY_ROLES, $sundays);

        if ($rota === null) {
            return;
        }

        $roles = $rota->roles->keyBy('name');

        foreach ($rota->dates as $i => $date) {
            $lineup = [
                'Song Leader' => [['Jane', null]],
                'Back ups' => [['Louis', null], ['Stephen', null], ['John', null]],
                'Electric Guitar' => [['Bob', null]],
                'Drum' => [['Kevin', null]],
                'Bass' => [['Joseph', null], ['Mary', null]],
                'Acoustic G' => [['James', 'support back up']],
                'Piano' => [['Peter', null], ['Matthew', null], ['Henry', 'supervising keys']],
            ];

            foreach ($lineup as $roleName => $who) {
                $role = $roles[$roleName];

                foreach ($who as [$first, $note]) {
                    $person = $this->people[$first];
                    RotaAssignment::create(['rota_date_id' => $date->getKey(), 'person_id' => $person->getKey(), 'rota_role_id' => $role->getKey(), 'note' => $note]);
                    RotaPublishedAssignment::create([
                        'rota_id' => $rota->getKey(),
                        'person_id' => $person->getKey(),
                        'person_name' => $person->name,
                        'rota_date_id' => $date->getKey(),
                        'rota_role_id' => $role->getKey(),
                        'calendar_entry_id' => $date->calendar_entry_id,
                        'date' => $date->date->format('Y-m-d'),
                        'label' => $date->label,
                        'role_name' => $role->name,
                        'role_sort' => $role->sort,
                        'note' => $note,
                    ]);
                }
            }

            foreach (['Jane', 'Bob', 'Joseph', 'James'] as $first) {
                $this->availability($date, $this->people[$first], $i === 3 && $first === 'Bob' ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available);
            }
        }

        PublicShare::query()->firstOrCreate(
            ['shareable_type' => $rota->getMorphClass(), 'shareable_id' => $rota->getKey(), 'kind' => PublicShares::PUBLIC_ROTA, 'revoked_at' => null],
            ['token' => Str::random(64)],
        );
    }

    private function mediaRota(PortalSection $section, $sundays): void
    {
        $rota = $this->newRota($section, 'Sunday Services', ['availability_open' => true, 'availability_requested_at' => now()], [
            ['Sound', ['sound']], ['Presentation', ['slides']], ['Stream', ['stream']],
        ], $sundays);

        if ($rota === null) {
            return;
        }

        foreach ($rota->dates->take(4) as $i => $date) {
            $this->availability($date, $this->people['Grace'], $i === 1 ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available);
            $this->availability($date, $this->people['Daniel'], $i === 2 ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available);
        }
    }

    private function specialEvents(PortalSection $section): void
    {
        $this->newRota($section, 'Special events', ['description' => 'Other events'], [
            ['Worship lead', ['vocal']], ['Backup', ['vocal']], ['Keyboard', ['keyboardist']], ['Guitar', ['guitarist']],
        ], []);
    }

    private function doorTeam(PortalSection $section, $sundays): void
    {
        $rota = $this->newRota($section, 'Door team', [
            'availability_open' => true,
            'availability_mode' => AvailabilityMode::UnavailableOnly,
            'availability_requested_at' => now(),
        ], [['Door', []], ['Welcome', []]], $sundays->take(4));

        if ($rota === null) {
            return;
        }

        $dates = $rota->dates->values();
        $this->availability($dates[0], $this->people['Samuel'], AvailabilityStatus::Unavailable);
        $this->availability($dates[2], $this->people['Samuel'], AvailabilityStatus::Unavailable);
        $this->availability($dates[1], $this->people['Esther'], AvailabilityStatus::Unavailable);
    }

    private function availability(RotaDate $date, Person $person, AvailabilityStatus $status): void
    {
        RotaAvailability::query()->firstOrCreate(
            ['rota_date_id' => $date->getKey(), 'person_id' => $person->getKey()],
            ['status' => $status, 'source' => 'portal'],
        );
    }
}
