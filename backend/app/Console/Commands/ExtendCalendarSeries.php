<?php

namespace App\Console\Commands;

use App\Models\CalendarSeries;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\PortalTime;
use Illuminate\Console\Command;

class ExtendCalendarSeries extends Command
{
    protected $signature = 'calendar:extend-series';

    protected $description = 'Add the next entries to every running calendar series';

    public function handle(CalendarSeriesService $service): int
    {
        $added = 0;

        CalendarSeries::query()
            ->where(fn ($q) => $q->whereNull('until')->orWhereDate('until', '>=', PortalTime::today()->format('Y-m-d')))
            ->each(function (CalendarSeries $series) use ($service, &$added) {
                $added += $service->extend($series);
            });

        $this->info("Added {$added} calendar entries.");

        return self::SUCCESS;
    }
}
