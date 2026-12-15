<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The calendar entries a rota covers. Only entries linked to the rota's section can be added,
 * and past entries are read-only (past means before today in the portal timezone).
 */
class RotaCalendar
{
    public function __construct(private CalendarEntries $entries, private CalendarSeriesService $series) {}

    /** Returns the new rota date, or null when an existing one was removed (with its availability and assignments). */
    public function toggleEntry(Rota $rota, CalendarEntry $entry): ?RotaDate
    {
        $this->guard($rota, $entry);

        $existing = $rota->dates()->where('calendar_entry_id', $entry->getKey())->first();

        if ($existing !== null) {
            $existing->delete();

            return null;
        }

        return $this->addEntry($rota, $entry);
    }

    /** Adds the entry; if a concurrent request already did, returns that row rather than failing on the unique index. */
    public function addEntry(Rota $rota, CalendarEntry $entry): RotaDate
    {
        $this->guard($rota, $entry);

        return $this->insert($rota, $entry);
    }

    /**
     * The insert in its own (nested: savepoint) transaction, so a unique violation from a double submit
     * leaves an outer PostgreSQL transaction usable. wasRecentlyCreated is false for the existing row.
     */
    private function insert(Rota $rota, CalendarEntry $entry): RotaDate
    {
        try {
            return DB::transaction(fn () => $rota->dates()->create(['calendar_entry_id' => $entry->getKey()]));
        } catch (UniqueConstraintViolationException) {
            return $rota->dates()->where('calendar_entry_id', $entry->getKey())->firstOrFail();
        }
    }

    /**
     * A one-off: adds the series' entries from today on that are linked to the section.
     * Entries the series' top-up creates later do not join automatically.
     *
     * @return int how many were added
     */
    public function addSeries(Rota $rota, CalendarSeries $series): int
    {
        $entries = $this->sectionEntries($rota->section)
            ->where('calendar_series_id', $series->getKey())
            ->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))
            ->whereNotIn('id', $rota->dates()->select('calendar_entry_id'))
            ->get();

        return DB::transaction(fn (): int => $entries
            ->filter(fn (CalendarEntry $entry): bool => $this->insert($rota, $entry)->wasRecentlyCreated)
            ->count());
    }

    /**
     * A new team entry (owned by and linked to the rota's section), added to the rota.
     *
     * @param  array<string, mixed>  $data  date, starts_at?, ends_at?, title, venue?
     */
    public function createTeamEntry(Rota $rota, User $by, array $data): RotaDate
    {
        return DB::transaction(function () use ($rota, $by, $data): RotaDate {
            $entry = $this->entries->create($by, ['type' => 'event'] + $this->only($data, ['date', 'starts_at', 'ends_at', 'title', 'venue']), $rota->section);

            return $this->addEntry($rota, $entry);
        });
    }

    /**
     * A new team series (owned by and linked to the rota's section) whose entries are added to the rota.
     *
     * @param  array<string, mixed>  $data  title, venue?, starts_at?, ends_at?, rule, starts_on, until?
     * @return int how many rota dates were added
     */
    public function createTeamSeries(Rota $rota, User $by, array $data): int
    {
        return DB::transaction(function () use ($rota, $by, $data): int {
            $series = $this->series->create($by, $this->only($data, ['title', 'venue', 'starts_at', 'ends_at', 'rule', 'starts_on', 'until']), $rota->section);

            return $this->addSeries($rota, $series);
        });
    }

    /**
     * Weeks (Monday first) covering the month. Each day lists the section's entries in time order,
     * with this rota's date on the entry when it covers it.
     *
     * @return list<list<array{date: CarbonImmutable, inMonth: bool, isToday: bool, isPast: bool, entries: list<array{entry: CalendarEntry, rotaDate: ?RotaDate}>}>>
     */
    public function month(Rota $rota, int $year, int $month): array
    {
        $first = CarbonImmutable::create($year, $month, 1, 0, 0, 0, PortalTime::timezone());
        $start = $first->startOfWeek(CarbonInterface::MONDAY);
        $end = $first->endOfMonth()->startOfDay()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
        $today = PortalTime::today()->format('Y-m-d');

        $entries = $this->sectionEntries($rota->section)
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->orderBy('date')
            ->orderByRaw("coalesce(starts_at, '00:00:00')")
            ->orderBy('id')
            ->get()
            ->groupBy(fn (CalendarEntry $entry) => $entry->date->format('Y-m-d'));

        $rotaDates = $rota->dates()
            ->whereIn('calendar_entry_id', $entries->flatten(1)->map->getKey()->all())
            ->get()
            ->keyBy('calendar_entry_id');

        $weeks = [];
        $week = [];

        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $week[] = [
                'date' => $day,
                'inMonth' => $day->month === $month && $day->year === $year,
                'isToday' => $key === $today,
                'isPast' => $key < $today,
                'entries' => $entries->get($key, collect())
                    ->map(fn (CalendarEntry $entry): array => ['entry' => $entry, 'rotaDate' => $rotaDates->get($entry->getKey())])
                    ->values()->all(),
            ];

            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
        }

        return $weeks;
    }

    /** @return Builder<CalendarEntry> */
    public function sectionEntries(PortalSection $section): Builder
    {
        return CalendarEntry::query()->whereHas('sections', fn (Builder $q) => $q->whereKey($section->getKey()));
    }

    private function guard(Rota $rota, CalendarEntry $entry): void
    {
        if (! $entry->sections()->whereKey($rota->portal_section_id)->exists()) {
            throw new InvalidArgumentException('That entry is not on this team\'s calendar.');
        }

        if ($entry->isPast()) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function only(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }
}
