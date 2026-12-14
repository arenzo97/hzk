<?php

namespace App\Portal\Calendar\Modules;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

interface CalendarModuleType
{
    /** The calendar_modules.kind value this type handles. */
    public function key(): string;

    /** The API/data shape for this module on an entry; null when it has nothing to show. */
    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array;

    /**
     * forEntry for many modules of this kind on many entries, with a fixed number of queries.
     *
     * @param  Collection<int, CalendarModule>  $modules
     * @param  list<int>  $entryIds
     * @return array<int, array<int, array>> entry id => module id => data, only where there is something to show
     */
    public function forEntries(Collection $modules, array $entryIds): array;

    public function render(CalendarModule $module, CalendarEntry $entry): ?View;
}
