<?php

namespace App\Filament\Resources\PortalSections\Pages;

use App\Filament\Resources\PortalSections\PortalSectionResource;
use App\Models\PortalSection;
use Filament\Resources\Pages\CreateRecord;

class CreatePortalSection extends CreateRecord
{
    protected static string $resource = PortalSectionResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['sort'] = ((int) PortalSection::max('sort')) + 1;

        return $data;
    }
}
