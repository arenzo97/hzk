<?php

namespace App\Filament\Resources\PortalFaqTopics\Pages;

use App\Filament\Resources\PortalFaqTopics\PortalFaqTopicResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPortalFaqTopics extends ListRecords
{
    protected static string $resource = PortalFaqTopicResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
