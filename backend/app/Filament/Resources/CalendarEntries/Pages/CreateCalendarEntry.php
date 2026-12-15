<?php

namespace App\Filament\Resources\CalendarEntries\Pages;

use App\Filament\Resources\CalendarEntries\CalendarEntryResource;
use App\Filament\Resources\CalendarEntries\Schemas\CalendarEntryForm;
use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCalendarEntry extends CreateRecord
{
    protected static string $resource = CalendarEntryResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        $created = CalendarEntryForm::create(auth()->user(), $data);

        return $created instanceof CalendarSeries
            ? ($created->entries()->orderBy('date')->first() ?? new CalendarEntry)
            : $created;
    }
}
