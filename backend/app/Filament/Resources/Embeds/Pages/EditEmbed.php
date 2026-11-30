<?php

namespace App\Filament\Resources\Embeds\Pages;

use App\Filament\Resources\Embeds\EmbedResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditEmbed extends EditRecord
{
    protected static string $resource = EmbedResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
