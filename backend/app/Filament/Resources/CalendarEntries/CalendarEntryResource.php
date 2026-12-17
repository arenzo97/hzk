<?php

namespace App\Filament\Resources\CalendarEntries;

use App\Filament\Resources\CalendarEntries\Pages\CreateCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\EditCalendarEntry;
use App\Filament\Resources\CalendarEntries\Pages\ListCalendarEntries;
use App\Filament\Resources\CalendarEntries\Schemas\CalendarEntryForm;
use App\Filament\Resources\CalendarEntries\Tables\CalendarEntriesTable;
use App\Filament\Support\CalendarDeleteScope;
use App\Models\CalendarEntry;
use App\Portal\Calendar\CalendarSeriesService;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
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
            ->recordActions([ActionGroup::make([EditAction::make(), self::deleteAction()])->icon('heroicon-m-ellipsis-vertical')]);
    }

    /** Delete through the service; for a series entry, "this" or "this and all following". */
    private static function deleteAction(): Action
    {
        return Action::make('delete')->label('Delete')->icon('heroicon-o-trash')->color('danger')
            ->authorize(fn (CalendarEntry $record): bool => (bool) auth()->user()?->can('delete', $record))
            ->requiresConfirmation()
            ->modalHeading('Delete entry')
            ->modalDescription(CalendarDeleteScope::DESCRIPTION)
            ->schema(fn (CalendarEntry $record): array => [CalendarDeleteScope::field(fn () => $record)])
            ->action(function (CalendarEntry $record, array $data): void {
                app(CalendarSeriesService::class)->delete(auth()->user(), $record, $data['scope'] ?? 'this');
                Notification::make()->success()->title('Deleted')->send();
            });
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
