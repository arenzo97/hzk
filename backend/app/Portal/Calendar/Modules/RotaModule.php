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
        return $this->forEntries(collect([$module]), [(int) $entry->getKey()])[$entry->getKey()][$module->getKey()] ?? null;
    }

    public function forEntries(Collection $modules, array $entryIds): array
    {
        $moduleOfSection = $modules->mapWithKeys(fn (CalendarModule $m): array => [(int) $m->portal_section_id => (int) $m->getKey()]);

        $byEntry = RotaPublishedAssignment::query()
            ->whereIn('calendar_entry_id', $entryIds)
            ->whereHas('rota', fn ($q) => $q
                ->whereIn('portal_section_id', $moduleOfSection->keys()->all())
                ->where('status', RotaStatus::Published->value))
            ->with(['rota:id,name,portal_section_id', 'person:id,first_name,last_name'])
            ->orderBy('rota_id')->orderBy('role_sort')->orderBy('id')
            ->get()
            ->groupBy(fn ($a): int => (int) $a->calendar_entry_id);

        $result = [];

        foreach ($byEntry as $entryId => $assignments) {
            foreach ($assignments->groupBy(fn ($a): int => (int) $a->rota->portal_section_id) as $sectionId => $inSection) {
                $result[(int) $entryId][$moduleOfSection[(int) $sectionId]] = $this->shape($inSection);
            }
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
                    'person_id' => $a->person_id === null ? null : (int) $a->person_id,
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
