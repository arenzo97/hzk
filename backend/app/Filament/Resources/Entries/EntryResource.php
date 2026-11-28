<?php

namespace App\Filament\Resources\Entries;

use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\PageResource\Schemas\PageFields;
use App\Models\Page;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Posts inside a collection page (articles, blog posts, sermons...).
 * Nested under PageResource: /admin/pages/{page}/entries/...
 */
class EntryResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static ?string $parentResource = PageResource::class;

    protected static ?string $slug = 'entries';

    protected static ?string $modelLabel = 'post';

    protected static ?string $pluralModelLabel = 'posts';

    protected static ?string $recordTitleAttribute = 'title';

    /**
     * Parent and child are both Page, so name the self-referencing relationships explicitly.
     */
    public static function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        return PageResource::asParent(static::class)
            ->relationship('entries')
            ->inverseRelationship('parent');
    }

    public static function form(Schema $schema): Schema
    {
        $parent = fn ($livewire): ?Page => $livewire->getParentRecord();

        return $schema
            ->schema([
                Section::make('Details')
                    ->columns(2)
                    ->schema([
                        PageFields::title(),
                        PageFields::slug($parent),
                    ]),

                PageFields::content()
                    ->label('Post content')
                    ->required(),

                Section::make('Listing card')
                    ->description('Optional: how this post appears on the collection page.')
                    ->collapsible()
                    ->collapsed(fn (?Page $record): bool => blank($record?->excerpt) && blank($record?->image))
                    ->schema([
                        Textarea::make('excerpt')
                            ->label('Summary')
                            ->rows(3)
                            ->maxLength(500)
                            ->helperText('Leave empty to use the start of the post.'),
                        FileUpload::make('image')
                            ->label('Featured image')
                            ->image()
                            ->disk('public')
                            ->directory('pages/images'),
                    ]),

                Section::make('Publishing')
                    ->columns(2)
                    ->schema([
                        Toggle::make('published')
                            ->default(false),
                        DateTimePicker::make('published_at')
                            ->label('Publish date')
                            ->helperText('Leave empty to use the time it is published. A future date schedules it.'),
                    ]),
            ])
            ->columns(1);
    }

    public static function getPages(): array
    {
        return [
            'create' => CreateEntry::route('/create'),
            'edit' => EditEntry::route('/{record}/edit'),
        ];
    }
}
