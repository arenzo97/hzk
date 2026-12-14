<?php

namespace App\Portal\Calendar\Modules;

use App\Enums\RotaStatus;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\RotaPublishedAssignment;
use Illuminate\Contracts\View\View;

/** Reads the published snapshot only, so drafts never reach the calendar. */
final class RotaModule implements CalendarModuleType
{
    public function key(): string
    {
        return 'rota';
    }

    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array
    {
        $assignments = RotaPublishedAssignment::query()
            ->where('calendar_entry_id', $entry->getKey())
            ->whereHas('rota', fn ($q) => $q
                ->where('portal_section_id', $module->portal_section_id)
                ->where('status', RotaStatus::Published->value))
            ->with(['rota:id,name', 'person:id,first_name,last_name'])
            ->orderBy('rota_id')->orderBy('role_sort')->orderBy('id')
            ->get();

        if ($assignments->isEmpty()) {
            return null;
        }

        $rotas = $assignments->groupBy('rota_id')->map(fn ($inRota): array => [
            'name' => (string) $inRota->first()->rota->name,
            'roles' => $inRota->groupBy(fn ($a): string => $a->role_sort.'|'.$a->role_name)->map(fn ($inRole): array => [
                'name' => $inRole->first()->role_name,
                'people' => $inRole->map(fn ($a): array => [
                    'name' => (string) ($a->person?->name ?? $a->person_name),
                    'note' => null,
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
