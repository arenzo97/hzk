<?php

namespace App\Portal\Calendar\Modules;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Portal\Calendar\CalendarHtml;
use Illuminate\Contracts\View\View;

final class TextModule implements CalendarModuleType
{
    public function key(): string
    {
        return 'text';
    }

    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array
    {
        $body = CalendarText::query()
            ->where('calendar_module_id', $module->getKey())
            ->where('calendar_entry_id', $entry->getKey())
            ->value('body');

        $html = CalendarHtml::clean($body);

        return $html === null ? null : ['html' => $html];
    }

    public function render(CalendarModule $module, CalendarEntry $entry): ?View
    {
        $data = $this->forEntry($module, $entry);

        return $data === null ? null : view('portal.calendar.modules.text', ['module' => $module, 'html' => $data['html']]);
    }
}
