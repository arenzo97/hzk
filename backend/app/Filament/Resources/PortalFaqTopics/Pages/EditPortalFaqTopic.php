<?php

namespace App\Filament\Resources\PortalFaqTopics\Pages;

use App\Filament\Resources\PortalFaqTopics\PortalFaqTopicResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPortalFaqTopic extends EditRecord
{
    protected static string $resource = PortalFaqTopicResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
