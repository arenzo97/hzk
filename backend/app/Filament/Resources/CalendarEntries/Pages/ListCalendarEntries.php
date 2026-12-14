<?php

namespace App\Filament\Resources\CalendarEntries\Pages;

use App\Filament\Resources\CalendarEntries\CalendarEntryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCalendarEntries extends ListRecords
{
    protected static string $resource = CalendarEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
