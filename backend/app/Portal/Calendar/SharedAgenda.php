<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** A team's agenda for some dates, read as the team: what a public share link shows, with no viewer involved. */
final class SharedAgenda
{
    /**
     * Everything in range, oldest first, grouped by Y-m as the agenda page is; module content as the team sees it (published rota data only).
     *
     * @return array{section: PortalSection, from: CarbonImmutable, to: CarbonImmutable, months: Collection<string, Collection<int, CalendarEntry>>, blocks: array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>}
     */
    public static function for(PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $directory = new CalendarDirectory;
        $entries = $directory->entriesForSection($section, $from, $to);

        return [
            'section' => $section,
            'from' => $from,
            'to' => $to,
            'months' => $entries->groupBy(fn (CalendarEntry $e): string => $e->date->format('Y-m')),
            'blocks' => array_map(CalendarDirectory::agendaOrder(...), $directory->modulesForSection($section, $entries)),
        ];
    }
}
