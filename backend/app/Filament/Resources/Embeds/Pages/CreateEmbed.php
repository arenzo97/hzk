<?php

namespace App\Filament\Resources\Embeds\Pages;

use App\Filament\Resources\Embeds\EmbedResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmbed extends CreateRecord
{
    protected static string $resource = EmbedResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
