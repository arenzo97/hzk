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
     * forEntry for many modules of this kind with one query, keyed by module id.
     *
     * @param  Collection<int, CalendarModule>  $modules
     * @return array<int, array|null>
     */
    public function forEntryBatch(Collection $modules, CalendarEntry $entry): array;

    /**
     * Which of these modules (all of this kind) have content on which entries, with one query.
     *
     * @param  Collection<int, CalendarModule>  $modules
     * @param  list<int>  $entryIds
     * @return array<int, list<int>> entry id => ids of the modules with content on it
     */
    public function withContent(Collection $modules, array $entryIds): array;

    public function render(CalendarModule $module, CalendarEntry $entry): ?View;
}
