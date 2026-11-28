<?php

namespace App\Filament\Resources\Entries\Pages;

use App\Enums\PageTypesEnum;
use App\Filament\Resources\Entries\EntryResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEntry extends CreateRecord
{
    protected static string $resource = EntryResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] = auth()->id();
        $data['type'] = PageTypesEnum::BASIC->value;

        return $data;
    }
}
