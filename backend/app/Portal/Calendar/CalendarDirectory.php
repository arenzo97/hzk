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

        $modules = CalendarModule::query()
            ->with('section:id,name,sort')
            ->whereIn('portal_section_id', $linked)
            ->where(fn ($q) => $q
                ->where('portal_section_id', $section->getKey())
                ->orWhereHas('sharedWith', fn ($s) => $s->whereKey($section->getKey())))
            ->get()
            ->sortBy(fn (CalendarModule $m): array => [
                $m->portal_section_id === $section->getKey() ? 0 : 1,
                $m->section->sort,
                $m->section->getKey(),
                $m->sort,
                $m->getKey(),
            ])
            ->values();

        $result = [];

        foreach ($modules as $module) {
            $data = ModuleTypes::for($module)->forEntry($module, $entry);

            if ($data === null) {
                continue;
            }

            $result[] = [
                'module' => $module,
                'team' => $module->section,
                'own' => $module->portal_section_id === $section->getKey(),
                'data' => $data,
            ];
        }

        return $result;
    }

    /** Section visibility as the portal has it, or whoever holds Manage calendar (which grants portal access). */
    private function assertCanView(User $viewer, PortalSection $section): void
    {
        if ($viewer->cannot('viewInPortal', $section) && $viewer->cannot('Manage:CalendarEntry')) {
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
