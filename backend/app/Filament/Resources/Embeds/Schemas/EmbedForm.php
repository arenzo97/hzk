<?php

namespace App\Filament\Resources\Embeds\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class EmbedForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(static::fields())->columns(1);
    }

    /**
     * Shared with the "create embed" modal on the page form.
     */
    public static function fields(): array
    {
        return [
            TextInput::make('title')
                ->required()
                ->maxLength(255)
                ->helperText('Shown in the admin only, e.g. "Sunday livestream" or "Map to the building".'),

            Textarea::make('code')
                ->label('Embed code')
                ->required()
                ->rows(8)
                ->extraInputAttributes(['class' => 'font-mono text-sm'])
                ->helperText('Paste the embed code from YouTube, Google Maps, Google Forms etc. It is added to the page exactly as pasted, so only use code from sources you trust.'),
        ];
    }
}
