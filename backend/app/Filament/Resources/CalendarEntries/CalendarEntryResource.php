<?php

namespace App\Filament\Resources\CalendarEntries;

use App\Filament\Resources\CalendarEntries\Pages\CreateCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\EditCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\ListCalendarEntries;
use App\Filament\Resources\CalendarEntries\Schemas\CalendarEntryForm;
use App\Filament\Resources\CalendarEntries\Tables\CalendarEntriesTable;
use App\Models\CalendarEntry;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

class CalendarEntryResource extends Resource
{
    protected static ?string $model = CalendarEntry::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static string|UnitEnum|null $navigationGroup = 'Portal';

    protected static ?string $navigationLabel = 'Calendar';

    protected static ?string $modelLabel = 'calendar entry';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return CalendarEntryForm::configure($schema, creating: $schema->getOperation() === 'create');
    }

    public static function table(Table $table): Table
    {
        return CalendarEntriesTable::configure($table)
            ->recordActions([ActionGroup::make([EditAction::make(), DeleteAction::make()])->icon('heroicon-m-ellipsis-vertical')]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCalendarEntries::route('/'),
            'create' => CreateCalendarEntry::route('/create'),
            'edit' => EditCalendarEntry::route('/{record}/edit'),
        ];
    }
}
