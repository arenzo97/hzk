<?php

namespace App\Filament\Resources\CalendarEntries\Pages;

use App\Filament\Resources\CalendarEntries\CalendarEntryResource;
use App\Filament\Resources\CalendarEntries\Schemas\CalendarEntryForm;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCalendarEntry extends EditRecord
{
    protected static string $resource = CalendarEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return CalendarEntryForm::fill($this->getRecord());
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return CalendarEntryForm::update(auth()->user(), $record, $data);
    }
}
