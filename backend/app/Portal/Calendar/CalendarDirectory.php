<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\Modules\ModuleTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The one place the calendar is read from: what a viewer, looking from a section, may see. */
class CalendarDirectory
{
    /** @return Collection<int, CalendarEntry> */
    public function entriesFor(User $viewer, PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $this->assertCanView($viewer, $section);

        return $this->entriesForSection($section, $from, $to);
    }

    /**
     * entriesFor without a viewer: what the team itself has on, for reads made as the team.
     *
     * @return Collection<int, CalendarEntry>
     */
    public function entriesForSection(PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return CalendarEntry::query()
            ->whereBetween('date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->where(fn ($q) => $q
                ->where('type', CalendarEntryType::Holiday->value)
                ->orWhereHas('sections', fn ($s) => $s->whereKey($section->getKey())))
            ->with('sections')
            ->orderBy('date')->orderBy('starts_at')->orderBy('id')
            ->get();
    }

    /**
     * The viewer's coming entries across the active sections they are a member of (not every section ViewAll or
     * ManageAllMembers would show), plus holidays, each once, with the viewer's own published rota roles. Visibility
     * is entriesFor's for each member section; the queries are a fixed number per member section with entries.
     *
     * @return list<array{entry: CalendarEntry, sections: list<PortalSection>, you: list<string>}>|null null when the viewer is a member of no active section
     */
    public function upcomingForUser(User $viewer, CarbonImmutable $from, CarbonImmutable $to, int $limit): ?array
    {
        $sections = $viewer->person_id === null ? new Collection : PortalSection::query()
            ->active()
            ->whereHas('members', fn ($q) => $q->whereKey($viewer->person_id))
            ->ordered()
            ->get();

        if ($sections->isEmpty()) {
            return null;
        }

        $sectionIds = $sections->modelKeys();

        $entries = CalendarEntry::query()
            ->whereDate('date', '>=', $from->format('Y-m-d'))
            ->whereDate('date', '<=', $to->format('Y-m-d'))
            ->where(fn ($q) => $q
                ->where('type', CalendarEntryType::Holiday->value)
                ->orWhereHas('sections', fn ($s) => $s->whereIn('portal_sections.id', $sectionIds)))
            ->with(['sections' => fn ($q) => $q->whereIn('portal_sections.id', $sectionIds)])
            ->orderBy('date')->orderBy('starts_at')->orderBy('id')
            ->limit($limit)
            ->get();

        $me = $viewer->person_id === null ? null : (int) $viewer->person_id;
        $you = [];

        foreach ($sections as $section) {
            $linked = $entries->filter(fn (CalendarEntry $e): bool => $e->sections->contains($section));

            if ($linked->isEmpty()) {
                continue;
            }

            foreach ($this->modulesForEntries($viewer, $section, $linked) as $entryId => $blocks) {
                $you[$entryId] = [...($you[$entryId] ?? []), ...self::myRoles($blocks, $me)];
            }
        }

        $order = array_flip($sectionIds);

        return $entries->map(fn (CalendarEntry $e): array => [
            'entry' => $e,
            'sections' => $e->sections->sortBy(fn (PortalSection $s): int => $order[$s->getKey()])->values()->all(),
            'you' => array_values(array_unique($you[$e->getKey()] ?? [])),
        ])->all();
    }

    /**
     * The viewer's roles on the published rotas among these visible modules: "Bass", "Vocals (harmony)".
     *
     * @param  list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>  $blocks
     * @return list<string>
     */
    public static function myRoles(array $blocks, ?int $me): array
    {
        if ($me === null) {
            return [];
        }

        $roles = [];

        foreach ($blocks as $block) {
            if ($block['module']->kind !== CalendarModuleKind::Rota) {
                continue;
            }

            foreach ($block['data']['rotas'] as $rota) {
                foreach ($rota['roles'] as $role) {
                    foreach ($role['people'] as $person) {
                        if (($person['person_id'] ?? null) === $me) {
                            $roles[] = $role['name'].(filled($person['note'] ?? null) ? ' ('.$person['note'].')' : '');
                        }
                    }
                }
            }
        }

        return array_values(array_unique($roles));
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
        return $this->modulesForEntries($viewer, $section, collect([$entry]))[$entry->getKey()] ?? [];
    }

    /**
     * modulesFor for a page of entries, with a fixed number of queries however many entries and modules there are.
     * Entries with nothing visible are left out.
     *
     * @param  BaseCollection<int, CalendarEntry>  $entries
     * @return array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>> entry id => modules, in pop-up order
     */
    public function modulesForEntries(User $viewer, PortalSection $section, BaseCollection $entries): array
    {
        $this->assertCanView($viewer, $section);

        if (! $this->seesModules($viewer, $section)) {
            return [];
        }

        return $this->modulesForSection($section, $entries);
    }

    /**
     * modulesForEntries without a viewer: the section's own modules and those shared with it, for reads made as the team.
     *
     * @param  BaseCollection<int, CalendarEntry>  $entries
     * @return array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>
     */
    public function modulesForSection(PortalSection $section, BaseCollection $entries): array
    {
        $entryIds = $entries
            ->reject(fn (CalendarEntry $e): bool => $e->type === CalendarEntryType::Holiday)
            ->map(fn (CalendarEntry $e): int => (int) $e->getKey())
            ->values()->all();

        if ($entryIds === []) {
            return [];
        }

        $linkedById = DB::table('calendar_entry_section')
            ->whereIn('calendar_entry_id', $entryIds)
            ->get(['calendar_entry_id', 'portal_section_id'])
            ->groupBy(fn ($row): int => (int) $row->calendar_entry_id)
            ->map(fn (BaseCollection $rows): array => $rows->map(fn ($row): int => (int) $row->portal_section_id)->all())
            ->filter(fn (array $linked): bool => in_array((int) $section->getKey(), $linked, true));

        if ($linkedById->isEmpty()) {
            return [];
        }

        $modules = $this->visibleModules($section, $linkedById->flatten()->unique()->values()->all());
        $data = [];

        foreach ($modules->groupBy(fn (CalendarModule $m) => $m->kind->value) as $group) {
            foreach (ModuleTypes::for($group->first())->forEntries($group, $linkedById->keys()->all()) as $entryId => $byModule) {
                foreach ($byModule as $moduleId => $moduleData) {
                    $data[$entryId][$moduleId] = $moduleData;
                }
            }
        }

        $result = [];

        foreach ($entryIds as $entryId) {
            $linked = $linkedById->get($entryId);

            if ($linked === null) {
                continue;
            }

            foreach ($modules as $module) {
                if (! isset($data[$entryId][$module->getKey()]) || ! in_array((int) $module->portal_section_id, $linked, true)) {
                    continue;
                }

                $result[$entryId][] = [
                    'module' => $module,
                    'team' => $module->section,
                    'own' => (int) $module->portal_section_id === (int) $section->getKey(),
                    'data' => $data[$entryId][$module->getKey()],
                ];
            }
        }

        return $result;
    }

    /**
     * Agenda cards lead with the team's own Rota, then its other modules in settings order, then shared ones.
     *
     * @param  list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>  $blocks
     * @return list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>
     */
    public static function agendaOrder(array $blocks): array
    {
        return collect($blocks)
            ->sortBy(fn (array $b, int $i): array => [
                $b['own'] ? 0 : 1,
                $b['own'] && $b['module']->kind === CalendarModuleKind::Rota ? 0 : 1,
                $i,
            ])
            ->values()->all();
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
