<?php

namespace App\Filament\Resources\PortalSections;

use App\Filament\Resources\PortalSections\Pages\CreatePortalSection;
use App\Filament\Resources\PortalSections\Pages\EditPortalSection;
use App\Filament\Resources\PortalSections\Pages\ListPortalSections;
use App\Filament\Resources\PortalSections\RelationManagers\MembersRelationManager;
use App\Filament\Resources\PortalSections\RelationManagers\PagesRelationManager;
use App\Filament\Resources\PortalSections\Schemas\PortalSectionForm;
use App\Filament\Resources\PortalSections\Tables\PortalSectionsTable;
use App\Models\PortalSection;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

class PortalSectionResource extends Resource
{
    protected static ?string $model = PortalSection::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-group';

    protected static string|UnitEnum|null $navigationGroup = 'Portal';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return PortalSectionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PortalSectionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            MembersRelationManager::class,
            PagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPortalSections::route('/'),
            'create' => CreatePortalSection::route('/create'),
            'edit' => EditPortalSection::route('/{record}/edit'),
        ];
    }
}
