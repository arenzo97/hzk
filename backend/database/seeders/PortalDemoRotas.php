<?php

namespace Database\Seeders;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\RotaRole;
use App\Portal\PortalTime;
use App\Portal\Shares\PublicShares;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The rotas of PortalDemoSeeder: assignments and their published snapshots are written directly,
 * so nothing is sent. A rota that already exists is left alone, which keeps a second run a no-op.
 */
class PortalDemoRotas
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

    /**
     * @param  array<string, PortalSection>  $sections
     * @param  array<string, Person>  $people  by first name
     */
    public function __construct(private array $sections, private array $people) {}

    public function seed(): void
    {
        $this->worship();
        $this->media();
        $this->specialEvents();
        $this->doorTeam();
        $this->youth();
        $this->kids();
    }

    /** The Sunday Service entries: the last $back before today, then the next $ahead. */
    private function sundays(int $back, int $ahead): Collection
    {
        $today = PortalTime::today()->format('Y-m-d');

        return $this->entries('Sunday Service', $back, '<', $today, 'desc')->reverse()->values()
            ->merge($this->entries('Sunday Service', $ahead, '>=', $today, 'asc'));
    }

    private function entries(string $title, int $limit, string $operator, string $date, string $direction): Collection
    {
        return CalendarEntry::query()->where('title', $title)->whereDate('date', $operator, $date)
            ->orderBy('date', $direction)->orderBy('id', $direction)->limit($limit)->get();
    }

    private function worship(): void
    {
        $upcoming = $this->sundays(0, 8);
        $rota = $this->newRota('eg-worship', 'Sunday Services', $this->published([
            'availability_open' => true,
            'announcement' => "Venue: Main hall\nSet up time: 09:30",
            'published_announcement' => "Venue: Main hall\nSet up time: 09:30",
        ]), self::SUNDAY_ROLES, $this->sundays(8, 8));

        if ($rota === null) {
            return;
        }

        $dates = $rota->dates->keyBy('calendar_entry_id');
        $roles = $rota->roles->keyBy('name');
        $nextId = $upcoming->first()?->getKey();

        foreach ($this->sundays(8, 8)->values() as $n => $entry) {
            $date = $dates[$entry->getKey()];
            $future = $n - 8;

            foreach ($entry->getKey() === $nextId ? $this->nextLineup() : $this->worshipLineup($n, $future === 3 ? ['Bob'] : []) as $roleName => $who) {
                foreach ($who as [$first, $note]) {
                    $this->assign($rota, $date, $roles[$roleName], $this->people[$first], $note);
                }
            }

            if ($future >= 0) {
                foreach (['Jane', 'Bob', 'Joseph', 'James'] as $first) {
                    $this->availability($date, $this->people[$first], $future === 3 && $first === 'Bob' ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available);
                }
            }
        }

        $this->publicRota($rota);
    }

    /** The line-up everyone asked about: exactly this on the next Sunday. */
    private function nextLineup(): array
    {
        return [
            'Song Leader' => [['Jane', null]],
            'Back ups' => [['Louis', null], ['Stephen', null], ['John', null]],
            'Electric Guitar' => [['Bob', null]],
            'Drum' => [['Kevin', null]],
            'Bass' => [['Joseph', null], ['Mary', null]],
            'Acoustic G' => [['James', 'support back up']],
            'Piano' => [['Peter', null], ['Matthew', null], ['Henry', 'supervising keys']],
        ];
    }

    /**
     * @param  list<string>  $out  people unavailable on this date
     * @return array<string, list<array{0: string, 1: ?string}>>
     */
    private function worshipLineup(int $n, array $out): array
    {
        $used = array_fill_keys($out, true);
        $lineup = [
            'Song Leader' => $this->pick(['Jane', 'James', 'Louis'], 1, $n, $used),
            'Back ups' => $this->pick(['Louis', 'Stephen', 'John', 'Jane'], 2 + $n % 2, $n, $used),
            'Electric Guitar' => $this->pick(['Bob', 'James'], 1, $n + 1, $used),
            'Drum' => $this->pick(['Kevin'], 1, 0, $used),
            'Bass' => $this->pick(['Joseph', 'Mary'], $n % 3 === 0 ? 2 : 1, $n, $used),
            'Acoustic G' => $this->pick(['James', 'Bob'], 1, $n, $used),
            'Piano' => $this->pick(['Peter', 'Matthew', 'Henry'], $n % 3 === 2 ? 2 : 1, $n, $used),
        ];

        return array_map(fn (array $names): array => array_map(
            fn (string $first): array => [$first, match (true) {
                $first === 'Henry' => 'supervising keys',
                $first === 'James' && $n % 4 === 1 => 'support back up',
                default => null,
            }],
            $names,
        ), $lineup);
    }

    private function media(): void
    {
        $sundays = $this->sundays(4, 8);
        $rota = $this->newRota('media-and-tech-eg', 'Sunday Services', $this->published(['availability_open' => true]), [
            ['Sound', ['sound']], ['Presentation', ['slides']], ['Stream', ['stream']], ['Camera', ['camera']],
        ], $sundays);

        if ($rota === null) {
            return;
        }

        $team = ['Grace', 'Daniel', 'Ruth', 'Naomi', 'Isaac', 'Leah', 'Caleb'];
        $pools = ['Sound' => ['Grace', 'Naomi'], 'Presentation' => ['Daniel', 'Leah'], 'Stream' => ['Ruth', 'Caleb'], 'Camera' => ['Isaac', 'Caleb']];
        $dates = $rota->dates->keyBy('calendar_entry_id');
        $roles = $rota->roles->keyBy('name');

        foreach ($sundays->values() as $n => $entry) {
            $date = $dates[$entry->getKey()];
            $out = [];

            if ($n >= 4) {
                foreach ($team as $k => $first) {
                    $unavailable = ($n + $k) % 5 === 0;

                    if ($unavailable || ($n + $k) % 7 !== 3) {
                        $this->availability($date, $this->people[$first], $unavailable ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available);
                    }

                    $unavailable && $out[$first] = true;
                }
            }

            $used = $out;

            foreach ($pools as $roleName => $pool) {
                foreach ($this->pick($pool, 1, $n, $used) as $first) {
                    $this->assign($rota, $date, $roles[$roleName], $this->people[$first], $roleName === 'Sound' && $n % 4 === 1 ? 'Radio mic for the speaker' : null);
                }
            }
        }
    }

    private function specialEvents(): void
    {
        $this->newRota('eg-worship', 'Special events', ['description' => 'Other events'], [
            ['Worship lead', ['vocal']], ['Backup', ['vocal']], ['Keyboard', ['keyboardist']], ['Guitar', ['guitarist']],
        ], []);
    }

    private function doorTeam(): void
    {
        $sundays = $this->sundays(0, 4);
        $rota = $this->newRota('ushers', 'Door team', $this->published([
            'availability_open' => true,
            'availability_mode' => AvailabilityMode::UnavailableOnly,
        ]), [['Door', []], ['Welcome', []]], $sundays);

        if ($rota === null) {
            return;
        }

        $dates = $rota->dates->keyBy('calendar_entry_id');
        $ids = $sundays->pluck('id')->values();
        $answers = [[0, 'Samuel'], [2, 'Samuel'], [1, 'Esther']];
        $out = array_fill(0, 4, []);

        foreach ($answers as [$i, $first]) {
            $this->availability($dates[$ids[$i]], $this->people[$first], AvailabilityStatus::Unavailable);
            $out[$i][$first] = true;
        }

        $roles = $rota->roles->keyBy('name');
        $team = ['Samuel', 'Esther', 'Paul', 'Tobias', 'Miriam', 'Aaron', 'Lydia', 'Gideon'];

        foreach ($ids as $i => $id) {
            $used = $out[$i];

            foreach (['Door' => [2, 'Door at 10:00'], 'Welcome' => [2, null]] as $roleName => [$count, $note]) {
                foreach ($this->pick($team, $count, $i * 3, $used) as $first) {
                    $this->assign($rota, $dates[$id], $roles[$roleName], $this->people[$first], $roleName === 'Door' && $i === 1 ? $note : null);
                }
            }
        }
    }

    private function youth(): void
    {
        $fridays = $this->entries('Youth night', 6, '>=', PortalTime::today()->format('Y-m-d'), 'asc');
        $rota = $this->newRota('youth', 'Youth night team', $this->published(['availability_open' => true]), [
            ['Leader', ['leader']], ['Games', ['games']], ['Tuck shop', []],
        ], $fridays);

        if ($rota === null) {
            return;
        }

        $dates = $rota->dates->keyBy('calendar_entry_id');
        $roles = $rota->roles->keyBy('name');
        $pools = ['Leader' => ['Noah', 'Zoe'], 'Games' => ['Eli', 'Owen', 'Jonah'], 'Tuck shop' => ['Maya', 'Tessa']];

        foreach ($fridays->values() as $n => $entry) {
            $used = [];

            foreach ($pools as $roleName => $pool) {
                foreach ($this->pick($pool, $roleName === 'Games' ? 2 : 1, $n, $used) as $first) {
                    $this->assign($rota, $dates[$entry->getKey()], $roles[$roleName], $this->people[$first], $roleName === 'Tuck shop' && $n % 3 === 0 ? 'Bring the float' : null);
                }
            }
        }

        $this->publicRota($rota);
    }

    private function kids(): void
    {
        $sundays = $this->sundays(0, 8);
        $rota = $this->newRota('kids', 'Kids church', ['availability_open' => true, 'availability_requested_at' => now()], [
            ['Lead', ['lead']], ['Helper', ['helper']], ['Register', ['register']],
        ], $sundays);

        if ($rota === null) {
            return;
        }

        $dates = $rota->dates->keyBy('calendar_entry_id');
        $roles = $rota->roles->keyBy('name');
        $team = ['Hannah', 'Ben', 'Ivy', 'Josh', 'Rosa', 'Tim', 'Abby', 'Leo'];

        foreach ($sundays->values() as $n => $entry) {
            $date = $dates[$entry->getKey()];

            foreach ($team as $k => $first) {
                $noAccount = ! $this->people[$first]->hasAccount();

                if (($n + $k) % 3 !== 0) {
                    $this->availability($date, $this->people[$first], ($n + $k) % 4 === 1 ? AvailabilityStatus::Unavailable : AvailabilityStatus::Available, $noAccount ? 'public_link' : 'portal');
                }
            }

            if ($n < 3) {
                $used = [];

                foreach (['Lead' => [['Hannah', 'Ben'], 1], 'Helper' => [['Ivy', 'Abby', 'Josh'], 2], 'Register' => [['Rosa', 'Tim'], 1]] as $roleName => [$pool, $count]) {
                    foreach ($this->pick($pool, $count, $n, $used) as $first) {
                        RotaAssignment::create(['rota_date_id' => $date->getKey(), 'person_id' => $this->people[$first]->getKey(), 'rota_role_id' => $roles[$roleName]->getKey()]);
                    }
                }
            }
        }
    }

    /** Takes $count names from $pool in rotation from $offset, skipping anyone already in $used. */
    private function pick(array $pool, int $count, int $offset, array &$used): array
    {
        $names = [];

        for ($k = 0, $size = count($pool); $k < $size && count($names) < $count; $k++) {
            $first = $pool[($offset + $k) % $size];

            if (! isset($used[$first])) {
                $used[$first] = true;
                $names[] = $first;
            }
        }

        return $names;
    }

    /** @param  array<string, mixed>  $attributes */
    private function published(array $attributes): array
    {
        $now = now();

        return $attributes + ['status' => RotaStatus::Published, 'availability_requested_at' => $now, 'published_at' => $now, 'changes_published_at' => $now];
    }

    /**
     * @param  list<array{0: string, 1: list<string>}>  $roles
     * @param  iterable<CalendarEntry>  $entries
     * @return Rota|null null when the rota already exists, so a second run adds nothing
     */
    private function newRota(string $slug, string $name, array $attributes, array $roles, iterable $entries): ?Rota
    {
        $section = $this->sections[$slug];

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

    /** An assignment and, on a published rota, the snapshot the team sees. */
    private function assign(Rota $rota, RotaDate $date, RotaRole $role, Person $person, ?string $note): void
    {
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

    private function publicRota(Rota $rota): void
    {
        PublicShare::query()->firstOrCreate(
            ['shareable_type' => $rota->getMorphClass(), 'shareable_id' => $rota->getKey(), 'kind' => PublicShares::PUBLIC_ROTA, 'revoked_at' => null],
            ['token' => Str::random(64)],
        );
    }

    private function availability(RotaDate $date, Person $person, AvailabilityStatus $status, string $source = 'portal'): void
    {
        RotaAvailability::query()->firstOrCreate(
            ['rota_date_id' => $date->getKey(), 'person_id' => $person->getKey()],
            ['status' => $status, 'source' => $source],
        );
    }
}
