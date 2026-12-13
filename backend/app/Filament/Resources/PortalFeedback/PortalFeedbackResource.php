<?php

namespace App\Filament\Resources\PortalFeedback;

use App\Enums\FeedbackStatus;
use App\Filament\Resources\PortalFeedback\Pages\ListPortalFeedback;
use App\Filament\Resources\PortalFeedback\Pages\ViewPortalFeedback;
use App\Models\PortalFeedback;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class PortalFeedbackResource extends Resource
{
    protected static ?string $model = PortalFeedback::class;

    protected static ?string $modelLabel = 'feedback';

    protected static ?string $pluralModelLabel = 'feedback';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static string|UnitEnum|null $navigationGroup = 'Portal';

    protected static ?string $recordTitleAttribute = 'subject';

    public static function getNavigationBadge(): ?string
    {
        $count = PortalFeedback::query()->where('status', FeedbackStatus::New)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('user.name')->label('From')->placeholder('Deleted user'),
            TextEntry::make('user.email')->label('Email')->placeholder('Deleted user'),
            TextEntry::make('subject'),
            TextEntry::make('message')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-wrap']),
            TextEntry::make('status')->badge(),
            TextEntry::make('created_at')->label('Sent')->dateTime(),
            TextEntry::make('resolved_at')->dateTime()->placeholder('-'),
            TextEntry::make('resolver.name')->label('Resolved by')->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Sent')->dateTime()->sortable(),
                TextColumn::make('user.name')->label('From')->placeholder('Deleted user'),
                TextColumn::make('subject')->searchable()->limit(60),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                SelectFilter::make('status')->options(
                    collect(FeedbackStatus::cases())->mapWithKeys(fn ($case) => [$case->value => ucfirst($case->value)])->all()
                ),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPortalFeedback::route('/'),
            'view' => ViewPortalFeedback::route('/{record}'),
        ];
    }
}
