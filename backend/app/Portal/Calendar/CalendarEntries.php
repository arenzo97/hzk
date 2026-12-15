<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\CalendarEntryType;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Who may change calendar entries, and the changes themselves. Authorisation is
 * membership- and permission-based here, never Gate (Shield's Gate::before would
 * give super_admin a bypass of section rules).
 */
class CalendarEntries
{
    public const PERMISSION = 'Manage:CalendarEntry';

    public function __construct(private SectionDirectory $sections) {}

    public function holdsManage(User $user): bool
    {
        return $user->can(self::PERMISSION);
    }

    /** Central entries (owner null) are for Manage holders; a team's entries also for its Portal Admins. */
    public function canCreateFor(User $user, ?PortalSection $owner): bool
    {
        if ($this->holdsManage($user)) {
            return true;
        }

        return $owner !== null && $this->sections->canManageRotas($user, $owner);
    }

    /** Portal Admins lose a team entry once it is in the past. */
    public function canManageEntry(User $user, CalendarEntry $entry): bool
    {
        if ($this->holdsManage($user)) {
            return true;
        }

        return ! $entry->isCentral() && ! $entry->isPast() && $this->ownerAdmin($user, $entry);
    }

    /**
     * @param  array<string, mixed>  $data  type, date, starts_at?, ends_at?, title, venue?, section_ids
     */
    public function create(User $by, array $data, ?PortalSection $owner): CalendarEntry
    {
        if (! $this->canCreateFor($by, $owner)) {
            throw new AuthorizationException;
        }

        $data = $this->validated($data);
        $type = CalendarEntryType::from($data['type'] ?? 'event');

        if ($type === CalendarEntryType::Holiday && $owner !== null) {
            throw new AuthorizationException;
        }

        if ($data['date'] < PortalTime::today()->format('Y-m-d') && ! $this->holdsManage($by)) {
            throw new InvalidArgumentException('Past entries can only be changed by calendar managers.');
        }

        return DB::transaction(function () use ($by, $data, $owner, $type) {
            $entry = CalendarEntry::create([
                'type' => $type,
                'date' => $data['date'],
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'title' => $data['title'],
                'venue' => $data['venue'] ?? null,
                'owner_section_id' => $owner?->getKey(),
                'created_by' => $by->getKey(),
            ]);

            $entry->sections()->sync($this->sectionIds($by, $type, $owner, $data['section_ids'] ?? []));

            return $entry->load('sections');
        });
    }

    /**
     * @param  array<string, mixed>  $data  any of the create fields; absent keys are kept
     */
    public function update(User $by, CalendarEntry $entry, array $data): CalendarEntry
    {
        $this->authorise($by, $entry);

        $current = [
            'type' => $entry->type->value,
            'date' => $entry->date->format('Y-m-d'),
            'starts_at' => $this->time($entry->starts_at),
            'ends_at' => $this->time($entry->ends_at),
            'title' => $entry->title,
            'venue' => $entry->venue,
        ];
        $merged = $this->validated(array_merge($current, array_intersect_key($data, $current)));
        $type = CalendarEntryType::from($merged['type']);

        if ($type === CalendarEntryType::Holiday && ! $entry->isCentral()) {
            throw new InvalidArgumentException('A team entry cannot be a holiday.');
        }

        if ($merged['date'] < PortalTime::today()->format('Y-m-d') && ! $this->holdsManage($by)) {
            throw new InvalidArgumentException('Past entries can only be changed by calendar managers.');
        }

        return DB::transaction(function () use ($by, $entry, $merged, $type, $data) {
            $entry->update([
                'type' => $type,
                'date' => $merged['date'],
                'starts_at' => $merged['starts_at'],
                'ends_at' => $merged['ends_at'],
                'title' => $merged['title'],
                'venue' => $merged['venue'],
                'is_detached' => $entry->is_detached || $entry->calendar_series_id !== null,
            ]);

            if ($type === CalendarEntryType::Holiday) {
                $this->syncSections($entry, []);
            } elseif (array_key_exists('section_ids', $data) && $this->holdsManage($by)) {
                $this->syncSections($entry, $this->sectionIds($by, $type, $entry->ownerSection, $data['section_ids']));
            }

            return $entry->refresh()->load('sections');
        });
    }

    public function delete(User $by, CalendarEntry $entry): void
    {
        $this->authorise($by, $entry);

        $entry->delete();
    }

    /**
     * Takes a team off an entry, removing that team's rota dates on it (with their availability and
     * assignments). The owning team can't be unlinked: delete the entry instead.
     */
    public function unlinkSection(User $by, CalendarEntry $entry, PortalSection $section): void
    {
        $this->authorise($by, $entry);

        if ($entry->owner_section_id === $section->getKey()) {
            throw new InvalidArgumentException('The owning team cannot be unlinked from its own entry.');
        }

        DB::transaction(function () use ($entry, $section) {
            $this->removeSectionData($entry, [$section->getKey()]);
            $entry->sections()->detach($section->getKey());
        });
    }

    /**
     * Sets the entry's teams. Teams taken off lose their rota dates on the entry (with availability and
     * assignments) and their text notes on it, as unlinkSection() does. Call inside a transaction.
     *
     * @param  list<int>  $sectionIds
     */
    public function syncSections(CalendarEntry $entry, array $sectionIds): void
    {
        $this->removeSectionData($entry, $this->removedSections($entry, $sectionIds));
        $entry->sections()->sync($sectionIds);
    }

    /**
     * The ids of teams that would be taken off the entry by setting its teams to $sectionIds.
     *
     * @param  array<int, int|string>  $sectionIds
     * @return list<int>
     */
    public function removedSections(CalendarEntry $entry, array $sectionIds): array
    {
        $current = $entry->sections()->pluck('portal_sections.id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff($current, array_map('intval', $sectionIds)));
    }

    /** @param  list<int>  $sectionIds */
    private function removeSectionData(CalendarEntry $entry, array $sectionIds): void
    {
        if ($sectionIds === []) {
            return;
        }

        RotaDate::query()
            ->where('calendar_entry_id', $entry->getKey())
            ->whereIn('rota_id', Rota::query()->whereIn('portal_section_id', $sectionIds)->select('id'))
            ->delete();
        CalendarText::query()
            ->where('calendar_entry_id', $entry->getKey())
            ->whereIn('calendar_module_id', CalendarModule::query()->whereIn('portal_section_id', $sectionIds)->select('id'))
            ->delete();
    }

    /** Throws AuthorizationException, or InvalidArgumentException when only the entry being past stops an admin. */
    public function authorise(User $by, CalendarEntry $entry): void
    {
        if ($this->canManageEntry($by, $entry)) {
            return;
        }

        if (! $entry->isCentral() && $entry->isPast() && $this->ownerAdmin($by, $entry)) {
            throw new InvalidArgumentException('Past entries can only be changed by calendar managers.');
        }

        throw new AuthorizationException;
    }

    /**
     * Normalises times to H:i and validates the fields shared by entries and series.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validated(array $data): array
    {
        foreach (['starts_at', 'ends_at'] as $key) {
            $data[$key] = $this->time($data[$key] ?? null);
        }

        $afterStart = $data['starts_at'] !== null ? ['after:starts_at'] : [];

        return Validator::make($data, [
            'type' => ['nullable', 'in:event,holiday'],
            'date' => ['required', 'date_format:Y-m-d'],
            'title' => ['required', 'string', 'max:120'],
            'venue' => ['nullable', 'string', 'max:120'],
            'starts_at' => ['nullable', 'date_format:H:i'],
            'ends_at' => ['nullable', 'date_format:H:i', ...$afterStart],
            'section_ids' => ['nullable', 'array'],
        ])->validate() + $data;
    }

    public function time(mixed $value): ?string
    {
        return filled($value) ? substr((string) $value, 0, 5) : null;
    }

    /**
     * The teams to link: the owner plus the requested ones. Only Manage:CalendarEntry holders link other
     * teams; a Portal Admin's team entry is linked to their own section alone.
     *
     * @param  array<int, int|string>  $requested
     * @return list<int>
     */
    public function sectionIds(User $by, CalendarEntryType $type, ?PortalSection $owner, array $requested): array
    {
        if ($type === CalendarEntryType::Holiday) {
            return [];
        }

        $ids = collect($this->holdsManage($by) ? $requested : [])->map(fn ($id) => (int) $id);

        if ($owner !== null) {
            $ids->push($owner->getKey());
        }

        return PortalSection::query()->whereIn('id', $ids->unique())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function ownerAdmin(User $user, CalendarEntry $entry): bool
    {
        $owner = $entry->ownerSection;

        return $owner !== null && $this->sections->canManageRotas($user, $owner);
    }
}
