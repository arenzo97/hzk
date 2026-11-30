<?php

namespace App\Filament\Resources\Embeds\Pages;

use App\Filament\Resources\Embeds\EmbedResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEmbeds extends ListRecords
{
    protected static string $resource = EmbedResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
