<?php

namespace App\Portal\Calendar\Modules;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Portal\Calendar\CalendarHtml;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

final class TextModule implements CalendarModuleType
{
    public function key(): string
    {
        return 'text';
    }

    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array
    {
        return $this->forEntryBatch(collect([$module]), $entry)[$module->getKey()];
    }

    public function forEntryBatch(Collection $modules, CalendarEntry $entry): array
    {
        $bodies = CalendarText::query()
            ->whereIn('calendar_module_id', $modules->map(fn (CalendarModule $m) => $m->getKey())->all())
            ->where('calendar_entry_id', $entry->getKey())
            ->pluck('body', 'calendar_module_id');

        $result = [];

        foreach ($modules as $module) {
            $html = CalendarHtml::clean($bodies[$module->getKey()] ?? null);
            $result[$module->getKey()] = $html === null ? null : ['html' => $html];
        }

        return $result;
    }

    public function withContent(Collection $modules, array $entryIds): array
    {
        $result = [];

        CalendarText::query()
            ->whereIn('calendar_module_id', $modules->map(fn (CalendarModule $m) => $m->getKey())->all())
            ->whereIn('calendar_entry_id', $entryIds)
            ->get(['calendar_module_id', 'calendar_entry_id'])
            ->each(function (CalendarText $text) use (&$result): void {
                $result[(int) $text->calendar_entry_id][] = (int) $text->calendar_module_id;
            });

        return $result;
    }

    public function render(CalendarModule $module, CalendarEntry $entry): ?View
    {
        $data = $this->forEntry($module, $entry);

        return $data === null ? null : view('portal.calendar.modules.text', ['module' => $module, 'html' => $data['html']]);
    }
}
