<?php

namespace App\Portal\Calendar\Modules;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use Illuminate\Contracts\View\View;

interface CalendarModuleType
{
    /** The calendar_modules.kind value this type handles. */
    public function key(): string;

    /** The API/data shape for this module on an entry; null when it has nothing to show. */
    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array;

    public function render(CalendarModule $module, CalendarEntry $entry): ?View;
}
