<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\CalendarEntryType;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/** Recurring entries: real rows created up to 12 months ahead and topped up daily. */
class CalendarSeriesService
{
    public const HORIZON_MONTHS = 12;

    public function __construct(private CalendarEntries $entries) {}

    /**
     * @param  array<string, mixed>  $data  title, venue?, starts_at?, ends_at?, rule, starts_on, until?, section_ids
     */
    public function create(User $by, array $data, ?PortalSection $owner): CalendarSeries
    {
        if (! $this->entries->canCreateFor($by, $owner)) {
            throw new AuthorizationException;
        }

        $data = $this->entries->validated($data + ['date' => $data['starts_on'] ?? null]);
        $this->validateRule($data['rule'] ?? null);
        Validator::make($data, ['starts_on' => ['required', 'date_format:Y-m-d'], 'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on']])->validate();

        if ($data['starts_on'] < PortalTime::today()->format('Y-m-d') && ! $this->entries->holdsManage($by)) {
            throw new InvalidArgumentException('Past entries can only be changed by calendar managers.');
        }

        return DB::transaction(function () use ($by, $data, $owner) {
            $series = CalendarSeries::create([
                'title' => $data['title'],
                'venue' => $data['venue'] ?? null,
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
                'rule' => $data['rule'],
                'starts_on' => $data['starts_on'],
                'until' => $data['until'] ?? null,
                'owner_section_id' => $owner?->getKey(),
                'created_by' => $by->getKey(),
            ]);
            $series->sections()->sync($this->entries->sectionIds($by, CalendarEntryType::Event, $owner, $data['section_ids'] ?? []));

            $this->extend($series);

            return $series->load('sections');
        });
    }

    /**
     * Adds entries after the date generated up to (generated_until) up to the horizon, so a deleted
     * (cancelled) entry is never made again. Returns how many were added.
     */
    public function extend(CalendarSeries $series): int
    {
        $horizon = PortalTime::today()->addMonthsNoOverflow(self::HORIZON_MONTHS);
        $to = $series->until !== null ? min($horizon, CarbonImmutable::parse($series->until->format('Y-m-d'))) : $horizon;
        $start = CarbonImmutable::parse($series->starts_on->format('Y-m-d'));
        $after = $this->generatedUntil($series);

        $sectionIds = $series->sections()->pluck('portal_sections.id')->all();
        $added = 0;

        foreach ($this->occurrences($series->rule, $start, $to) as $date) {
            if ($after !== null && $date <= $after->format('Y-m-d')) {
                continue;
            }

            $entry = CalendarEntry::create([
                'calendar_series_id' => $series->getKey(),
                'type' => CalendarEntryType::Event,
                'date' => $date,
                'starts_at' => $series->starts_at,
                'ends_at' => $series->ends_at,
                'title' => $series->title,
                'venue' => $series->venue,
                'owner_section_id' => $series->owner_section_id,
                'created_by' => $series->created_by,
            ]);
            $entry->sections()->sync($sectionIds);
            $added++;
        }

        if ($after === null || $to > $after) {
            $series->update(['generated_until' => $to->format('Y-m-d')]);
        }

        return $added;
    }

    /** The cursor; series made before it existed (or by hand) fall back to their last entry. */
    private function generatedUntil(CalendarSeries $series): ?CarbonImmutable
    {
        if ($series->generated_until !== null) {
            return CarbonImmutable::parse($series->generated_until->format('Y-m-d'));
        }

        $last = $series->entries()->max('date');

        return $last !== null ? CarbonImmutable::parse(substr((string) $last, 0, 10)) : null;
    }

    /**
     * "This and following": ends the old series the day before $from and starts a new one
     * with the changes. Future entries that were not edited on their own move across.
     *
     * @param  array<string, mixed>  $data  title, venue, starts_at, ends_at, section_ids; absent keys are kept
     */
    public function updateFollowing(User $by, CalendarEntry $from, array $data): CalendarSeries
    {
        $old = $from->series;

        if ($old === null) {
            throw new InvalidArgumentException('This entry does not belong to a series.');
        }

        $this->entries->authorise($by, $from);

        $merged = $this->entries->validated([
            'date' => $from->date->format('Y-m-d'),
            'title' => $data['title'] ?? $old->title,
            'venue' => array_key_exists('venue', $data) ? $data['venue'] : $old->venue,
            'starts_at' => array_key_exists('starts_at', $data) ? $data['starts_at'] : $old->starts_at,
            'ends_at' => array_key_exists('ends_at', $data) ? $data['ends_at'] : $old->ends_at,
        ]);

        return DB::transaction(function () use ($by, $old, $from, $data, $merged) {
            $fromDate = $from->date->format('Y-m-d');
            // Only Manage:CalendarEntry holders change team links. Otherwise each moved entry keeps its own
            // teams, including ones a calendar manager linked to that entry alone.
            $relink = array_key_exists('section_ids', $data) && $this->entries->holdsManage($by);
            $sectionIds = $relink
                ? $this->entries->sectionIds($by, CalendarEntryType::Event, $old->ownerSection, $data['section_ids'])
                : $old->sections()->pluck('portal_sections.id')->map(fn ($id) => (int) $id)->all();
            $cursor = $this->generatedUntil($old);

            $new = CalendarSeries::create([
                'title' => $merged['title'],
                'venue' => $merged['venue'],
                'starts_at' => $merged['starts_at'],
                'ends_at' => $merged['ends_at'],
                'rule' => $old->rule,
                'starts_on' => $fromDate,
                'until' => $old->until?->format('Y-m-d'),
                'generated_until' => $cursor !== null && $cursor->format('Y-m-d') >= $fromDate ? $cursor->format('Y-m-d') : null,
                'owner_section_id' => $old->owner_section_id,
                'created_by' => $old->created_by,
            ]);
            $new->sections()->sync($sectionIds);

            $old->entries()
                ->where(fn ($q) => $q->where('is_detached', false)->orWhere('id', $from->getKey()))
                ->whereDate('date', '>=', $fromDate)
                ->get()
                ->each(function (CalendarEntry $entry) use ($new, $merged, $sectionIds, $relink) {
                    $entry->update([
                        'calendar_series_id' => $new->getKey(),
                        'is_detached' => false,
                        'title' => $merged['title'],
                        'venue' => $merged['venue'],
                        'starts_at' => $merged['starts_at'],
                        'ends_at' => $merged['ends_at'],
                    ]);
                    if ($relink) {
                        $this->entries->syncSections($entry, $sectionIds);
                    }
                });

            $old->update(['until' => CarbonImmutable::parse($fromDate)->subDay()->format('Y-m-d')]);

            if (! $old->entries()->exists()) {
                $old->delete();
            }

            return $new->load('sections');
        });
    }

    /**
     * Deletes one entry ($scope "this") or, for a series entry, it and every later one ("following").
     * Authorised like editing the entry; "following" also needs the right to manage the series.
     */
    public function delete(User $by, CalendarEntry $entry, string $scope = 'this'): void
    {
        $this->entries->authorise($by, $entry);

        if ($scope === 'following' && $entry->calendar_series_id !== null) {
            $this->deleteFuture($by, $entry->series, CarbonImmutable::parse($entry->date->format('Y-m-d'), PortalTime::timezone()));

            return;
        }

        $this->entries->delete($by, $entry);
    }

    /** Deletes entries from $from (never earlier than today) onward and stops the series; earlier entries stay. */
    public function deleteFuture(User $by, CalendarSeries $series, ?CarbonImmutable $from = null): void
    {
        if (! $this->entries->canCreateFor($by, $series->ownerSection)) {
            throw new AuthorizationException;
        }

        $today = PortalTime::today();
        $cutoff = $from !== null && $from->greaterThan($today) ? $from : $today;

        DB::transaction(function () use ($series, $cutoff) {
            $series->entries()->whereDate('date', '>=', $cutoff->format('Y-m-d'))->delete();

            if ($series->entries()->exists()) {
                $series->update(['until' => $cutoff->subDay()->format('Y-m-d')]);
            } else {
                $series->delete();
            }
        });
    }

    /**
     * Dates (Y-m-d) the rule produces from $from to $to, both included. For a weekly rule
     * with an interval, $from is the anchor week.
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public function occurrences(array $rule, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $weekday = (int) $rule['weekday'];
        $dates = [];

        if ($rule['freq'] === 'weekly') {
            $day = $from->addDays(($weekday - $from->dayOfWeekIso + 7) % 7);

            while ($day <= $to) {
                $dates[] = $day->format('Y-m-d');
                $day = $day->addWeeks(max(1, (int) ($rule['interval'] ?? 1)));
            }

            return $dates;
        }

        $nth = (int) $rule['nth'];
        $month = $from->startOfMonth();

        while ($month <= $to) {
            $day = $nth === -1 ? $month->lastOfMonth($weekday % 7) : $month->nthOfMonth($nth, $weekday % 7);

            if ($day >= $from && $day <= $to) {
                $dates[] = $day->format('Y-m-d');
            }

            $month = $month->addMonthNoOverflow();
        }

        return $dates;
    }

    /** @param  array<string, mixed>|null  $rule */
    private function validateRule(?array $rule): void
    {
        Validator::make(['rule' => $rule ?? []], [
            'rule.freq' => ['required', 'in:weekly,monthly'],
            'rule.weekday' => ['required', 'integer', 'between:1,7'],
            'rule.interval' => ['required_if:rule.freq,weekly', 'integer', 'min:1', 'max:52'],
            'rule.nth' => ['required_if:rule.freq,monthly', 'integer', 'in:1,2,3,4,-1'],
        ])->validate();
    }
}
