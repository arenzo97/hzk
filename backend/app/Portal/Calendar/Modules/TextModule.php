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
        return $this->forEntries(collect([$module]), [(int) $entry->getKey()])[$entry->getKey()][$module->getKey()] ?? null;
    }

    public function forEntries(Collection $modules, array $entryIds): array
    {
        $result = [];

        CalendarText::query()
            ->whereIn('calendar_module_id', $modules->map(fn (CalendarModule $m) => $m->getKey())->all())
            ->whereIn('calendar_entry_id', $entryIds)
            ->get(['calendar_module_id', 'calendar_entry_id', 'body'])
            ->each(function (CalendarText $text) use (&$result): void {
                $html = CalendarHtml::clean($text->body);

                if ($html !== null) {
                    $result[(int) $text->calendar_entry_id][(int) $text->calendar_module_id] = ['html' => $html];
                }
            });

        return $result;
    }

    public function render(CalendarModule $module, CalendarEntry $entry): ?View
    {
        $data = $this->forEntry($module, $entry);

        return $data === null ? null : view('portal.calendar.modules.text', ['module' => $module, 'html' => $data['html']]);
    }
}
