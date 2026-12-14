<?php

namespace App\Portal\Calendar\Modules;

use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\RotaPublishedAssignment;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

/** Reads the published snapshot only, so drafts never reach the calendar. */
final class RotaModule implements CalendarModuleType
{
    public function key(): string
    {
        return 'rota';
    }

    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array
    {
        return $this->forEntryBatch(collect([$module]), $entry)[$module->getKey()];
    }

    public function forEntryBatch(Collection $modules, CalendarEntry $entry): array
    {
        $bySection = RotaPublishedAssignment::query()
            ->where('calendar_entry_id', $entry->getKey())
            ->whereHas('rota', fn ($q) => $q
                ->whereIn('portal_section_id', $modules->map(fn (CalendarModule $m) => $m->portal_section_id)->all())
                ->where('status', RotaStatus::Published->value))
            ->with(['rota:id,name,portal_section_id', 'person:id,first_name,last_name'])
            ->orderBy('rota_id')->orderBy('role_sort')->orderBy('id')
            ->get()
            ->groupBy(fn ($a): int => (int) $a->rota->portal_section_id);

        $result = [];

        foreach ($modules as $module) {
            $assignments = $bySection->get((int) $module->portal_section_id);
            $result[$module->getKey()] = $assignments === null || $assignments->isEmpty() ? null : $this->shape($assignments);
        }

        return $result;
    }

    public function withContent(Collection $modules, array $entryIds): array
    {
        $moduleOfSection = $modules->mapWithKeys(fn (CalendarModule $m): array => [(int) $m->portal_section_id => (int) $m->getKey()]);

        $pairs = RotaPublishedAssignment::query()
            ->join('rotas', 'rotas.id', '=', 'rota_published_assignments.rota_id')
            ->whereIn('rota_published_assignments.calendar_entry_id', $entryIds)
            ->whereIn('rotas.portal_section_id', $moduleOfSection->keys()->all())
            ->where('rotas.status', RotaStatus::Published->value)
            ->distinct()
            ->get(['rota_published_assignments.calendar_entry_id', 'rotas.portal_section_id']);

        $result = [];

        foreach ($pairs as $pair) {
            $result[(int) $pair->calendar_entry_id][] = $moduleOfSection[(int) $pair->portal_section_id];
        }

        return $result;
    }

    private function shape(Collection $assignments): array
    {
        $rotas = $assignments->groupBy('rota_id')->map(fn ($inRota): array => [
            'name' => (string) $inRota->first()->rota->name,
            'roles' => $inRota->groupBy(fn ($a): string => $a->role_sort.'|'.$a->role_name)->map(fn ($inRole): array => [
                'name' => $inRole->first()->role_name,
                'people' => $inRole->map(fn ($a): array => [
                    'name' => (string) ($a->person?->name ?? $a->person_name),
                    'note' => $a->note,
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();

        return ['rotas' => $rotas];
    }

    public function render(CalendarModule $module, CalendarEntry $entry): ?View
    {
        $data = $this->forEntry($module, $entry);

        return $data === null ? null : view('portal.calendar.modules.rota', ['module' => $module, 'rotas' => $data['rotas']]);
    }
}
