<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\CalendarEntryType;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\Modules\ModuleTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The one place the calendar is read from: what a viewer, looking from a section, may see. */
class CalendarDirectory
{
    /** @return Collection<int, CalendarEntry> */
    public function entriesFor(User $viewer, PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $this->assertCanView($viewer, $section);

        return CalendarEntry::query()
            ->whereBetween('date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->where(fn ($q) => $q
                ->where('type', CalendarEntryType::Holiday->value)
                ->orWhereHas('sections', fn ($s) => $s->whereKey($section->getKey())))
            ->with('sections')
            ->orderBy('date')->orderBy('starts_at')->orderBy('id')
            ->get();
    }

    public function findEntry(User $viewer, PortalSection $section, int $entryId): CalendarEntry
    {
        $this->assertCanView($viewer, $section);

        $entry = CalendarEntry::query()
            ->whereKey($entryId)
            ->where(fn ($q) => $q
                ->where('type', CalendarEntryType::Holiday->value)
                ->orWhereHas('sections', fn ($s) => $s->whereKey($section->getKey())))
            ->first();

        return $entry ?? throw new NotFoundHttpException;
    }

    /** @return list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}> */
    public function modulesFor(User $viewer, PortalSection $section, CalendarEntry $entry): array
    {
        $this->assertCanView($viewer, $section);

        if ($entry->type === CalendarEntryType::Holiday || ! $this->seesModules($viewer, $section)) {
            return [];
        }

        $linked = $entry->sections()->pluck('portal_sections.id')->all();

        if (! in_array($section->getKey(), $linked, true)) {
            return [];
        }

        $modules = $this->visibleModules($section, $linked);

        $data = [];

        foreach ($modules->groupBy(fn (CalendarModule $m) => $m->kind->value) as $group) {
            $data += ModuleTypes::for($group->first())->forEntryBatch($group, $entry);
        }

        $result = [];

        foreach ($modules as $module) {
            if ($data[$module->getKey()] === null) {
                continue;
            }

            $result[] = [
                'module' => $module,
                'team' => $module->section,
                'own' => (int) $module->portal_section_id === $section->getKey(),
                'data' => $data[$module->getKey()],
            ];
        }

        return $result;
    }

    /**
     * For agenda rows: the names of the visible modules with content on each entry, in pop-up order.
     *
     * @param  Collection<int, CalendarEntry>  $entries  with their sections loaded
     * @return array<int, list<string>> entry id => module names
     */
    public function markersFor(User $viewer, PortalSection $section, Collection $entries): array
    {
        $this->assertCanView($viewer, $section);

        if (! $this->seesModules($viewer, $section)) {
            return [];
        }

        $linkedById = $entries
            ->reject(fn (CalendarEntry $e): bool => $e->type === CalendarEntryType::Holiday)
            ->mapWithKeys(fn (CalendarEntry $e): array => [$e->getKey() => $e->sections->map(fn ($s): int => (int) $s->getKey())->all()])
            ->filter(fn (array $linked): bool => in_array($section->getKey(), $linked, true));

        if ($linkedById->isEmpty()) {
            return [];
        }

        $modules = $this->visibleModules($section, $linkedById->flatten()->unique()->values()->all());
        $withContent = [];

        foreach ($modules->groupBy(fn (CalendarModule $m) => $m->kind->value) as $group) {
            foreach (ModuleTypes::for($group->first())->withContent($group, $linkedById->keys()->all()) as $entryId => $moduleIds) {
                foreach ($moduleIds as $moduleId) {
                    $withContent[$entryId][$moduleId] = true;
                }
            }
        }

        $markers = [];

        foreach ($linkedById as $entryId => $linked) {
            $names = $modules
                ->filter(fn (CalendarModule $m): bool => isset($withContent[$entryId][$m->getKey()]) && in_array((int) $m->portal_section_id, $linked, true))
                ->map(fn (CalendarModule $m): string => $m->name)
                ->values()->all();

            if ($names !== []) {
                $markers[$entryId] = $names;
            }
        }

        return $markers;
    }

    /**
     * The section's own modules and those shared with it, from active sections among $sectionIds,
     * own first, then by section and module order.
     *
     * @param  list<int>  $sectionIds
     * @return BaseCollection<int, CalendarModule>
     */
    private function visibleModules(PortalSection $section, array $sectionIds): BaseCollection
    {
        return CalendarModule::query()
            ->with('section')
            ->whereIn('portal_section_id', $sectionIds)
            ->whereHas('section', fn ($q) => $q->where('is_active', true))
            ->where(fn ($q) => $q
                ->where('portal_section_id', $section->getKey())
                ->orWhereHas('sharedWith', fn ($s) => $s->whereKey($section->getKey())))
            ->get()
            ->sortBy(fn (CalendarModule $m): array => [
                (int) $m->portal_section_id === $section->getKey() ? 0 : 1,
                $m->section->sort,
                $m->section->getKey(),
                $m->sort,
                $m->getKey(),
            ])
            ->values();
    }

    /** Section visibility exactly as SectionDirectory::findForUser has it. */
    private function assertCanView(User $viewer, PortalSection $section): void
    {
        if ($viewer->cannot('viewInPortal', $section)) {
            throw new NotFoundHttpException;
        }
    }

    /** Module content is for the section's own members and ViewAll holders; Manage calendar alone sees entry details only. */
    private function seesModules(User $viewer, PortalSection $section): bool
    {
        if ($viewer->can('ViewAll:PortalSection')) {
            return true;
        }

        return $section->is_active && $viewer->portalRoleIn($section) !== null;
    }
}
