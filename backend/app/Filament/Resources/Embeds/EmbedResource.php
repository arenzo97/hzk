<?php

namespace App\Filament\Resources\Embeds;

use App\Filament\Resources\Embeds\Pages\CreateEmbed;
use App\Filament\Resources\Embeds\Pages\EditEmbed;
use App\Filament\Resources\Embeds\Pages\ListEmbeds;
use App\Filament\Resources\Embeds\Schemas\EmbedForm;
use App\Filament\Resources\Embeds\Tables\EmbedsTable;
use App\Models\Embed;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

class EmbedResource extends Resource
{
    protected static ?string $model = Embed::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-code-bracket-square';

    protected static string|UnitEnum|null $navigationGroup = 'Website';

    protected static ?string $navigationLabel = 'Embeds';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return EmbedForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmbedsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmbeds::route('/'),
            'create' => CreateEmbed::route('/create'),
            'edit' => EditEmbed::route('/{record}/edit'),
        ];
    }
}
