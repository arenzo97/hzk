<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\Rota;
use App\Models\RotaDate;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The dates a rota covers. Past means before today in the portal timezone; today is still editable. */
class RotaCalendar
{
    public const MAX_PATTERN_DATES = 60;

    /** Returns the new date, or null when an existing one was removed (with its availability and assignments). */
    public function toggleDate(Rota $rota, CarbonImmutable $date): ?RotaDate
    {
        $this->guardNotPast($date);

        $existing = $rota->dates()->whereDate('date', $date->format('Y-m-d'))->first();

        if ($existing !== null) {
            $existing->delete();

            return null;
        }

        return $this->addDate($rota, $date);
    }

    /** Adds the date; if a concurrent request already did, returns that row rather than failing on the unique index. */
    public function addDate(Rota $rota, CarbonImmutable $date): RotaDate
    {
        $this->guardNotPast($date);

        try {
            return DB::transaction(fn () => $rota->dates()->create(['date' => $date->format('Y-m-d')]));
        } catch (UniqueConstraintViolationException) {
            return $rota->dates()->whereDate('date', $date->format('Y-m-d'))->firstOrFail();
        }
    }

    /** @return int how many dates were added */
    public function addPattern(Rota $rota, int $isoWeekday, CarbonImmutable $from, CarbonImmutable $to): int
    {
        if ($isoWeekday < 1 || $isoWeekday > 7) {
            throw new InvalidArgumentException('The weekday must be 1 (Monday) to 7 (Sunday).');
        }

        $today = PortalTime::today()->format('Y-m-d');
        $candidates = [];

        for ($day = $from->startOfDay(); $day->format('Y-m-d') <= $to->format('Y-m-d'); $day = $day->addDay()) {
            if ($day->dayOfWeekIso === $isoWeekday && $day->format('Y-m-d') >= $today) {
                $candidates[] = $day->format('Y-m-d');
            }
        }

        if (count($candidates) > self::MAX_PATTERN_DATES) {
            throw new InvalidArgumentException('That range would add more than '.self::MAX_PATTERN_DATES.' dates.');
        }

        return DB::transaction(function () use ($rota, $candidates): int {
            $existing = $rota->dates()->get()->map(fn (RotaDate $date) => $date->date->format('Y-m-d'))->all();
            $new = array_values(array_diff($candidates, $existing));

            foreach ($new as $date) {
                $rota->dates()->create(['date' => $date]);
            }

            return count($new);
        });
    }

    public function updateDate(RotaDate $date, ?string $label, ?string $notes): void
    {
        $this->guardNotPast($date->date);

        $date->update(['label' => blank($label) ? null : trim($label), 'notes' => blank($notes) ? null : trim($notes)]);
    }

    /**
     * Weeks (Monday first) covering the month, each day as
     * {date, inMonth, isToday, isPast, rotaDate}.
     *
     * @return list<list<array{date: CarbonImmutable, inMonth: bool, isToday: bool, isPast: bool, rotaDate: ?RotaDate}>>
     */
    public function month(Rota $rota, int $year, int $month): array
    {
        $first = CarbonImmutable::create($year, $month, 1, 0, 0, 0, PortalTime::timezone());
        $start = $first->startOfWeek(CarbonInterface::MONDAY);
        $end = $first->endOfMonth()->startOfDay()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
        $today = PortalTime::today()->format('Y-m-d');

        $dates = $rota->dates()
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get()
            ->keyBy(fn (RotaDate $date) => $date->date->format('Y-m-d'));

        $weeks = [];
        $week = [];

        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $week[] = [
                'date' => $day,
                'inMonth' => $day->month === $month && $day->year === $year,
                'isToday' => $key === $today,
                'isPast' => $key < $today,
                'rotaDate' => $dates->get($key),
            ];

            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
        }

        return $weeks;
    }

    private function guardNotPast(CarbonInterface $date): void
    {
        if ($date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Past dates cannot be changed.');
        }
    }
}
