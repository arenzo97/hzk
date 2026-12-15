<?php

namespace App\Filament\Resources\PortalFaqTopics\Pages;

use App\Filament\Resources\PortalFaqTopics\PortalFaqTopicResource;
use App\Models\PortalFaqTopic;
use Filament\Resources\Pages\CreateRecord;

class CreatePortalFaqTopic extends CreateRecord
{
    protected static string $resource = PortalFaqTopicResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['sort'] = ((int) PortalFaqTopic::max('sort')) + 1;

        return $data;
    }
}
