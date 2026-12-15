<?php

namespace App\Filament\Resources\PortalFaqTopics;

use App\Filament\Resources\PortalFaqTopics\Pages\CreatePortalFaqTopic;
use App\Filament\Resources\PortalFaqTopics\Pages\EditPortalFaqTopic;
use App\Filament\Resources\PortalFaqTopics\Pages\ListPortalFaqTopics;
use App\Models\PortalFaqTopic;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PortalFaqTopicResource extends Resource
{
    protected static ?string $model = PortalFaqTopic::class;

    protected static ?string $modelLabel = 'FAQ topic';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static string|UnitEnum|null $navigationGroup = 'Portal';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(200)->columnSpanFull(),
            MarkdownEditor::make('body')->required()->columnSpanFull(),
            Toggle::make('is_published')->label('Published')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('title')->searchable(),
                IconColumn::make('is_published')->label('Published')->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPortalFaqTopics::route('/'),
            'create' => CreatePortalFaqTopic::route('/create'),
            'edit' => EditPortalFaqTopic::route('/{record}/edit'),
        ];
    }
}
