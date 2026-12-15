<?php

namespace App\Filament\Resources\PortalSections\RelationManagers;

use App\Models\Page;
use App\Portal\Sections\SectionPages;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PagesRelationManager extends RelationManager
{
    protected static string $relationship = 'pages';

    protected static ?string $title = 'Website pages';

    public function isReadOnly(): bool
    {
        return false;
    }

    private static function canManage(): bool
    {
        return auth()->user()?->can('Update:PortalSection') ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('slug'),
                IconColumn::make('published')->boolean(),
                TextColumn::make('site_link')
                    ->label('On the site')
                    ->state('Open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Page $record): string => app(SectionPages::class)->urlFor($record), shouldOpenInNewTab: true),
            ])
            ->reorderable('portal_section_page.sort', self::canManage())
            ->headerActions([
                AttachAction::make()
                    ->label('Add a page')
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage())
                    ->mutateDataUsing(fn (array $data): array => $data + [
                        'sort' => ((int) DB::table('portal_section_page')->where('portal_section_id', $this->getOwnerRecord()->getKey())->max('sort')) + 1,
                    ])
                    ->preloadRecordSelect()
                    ->recordSelectOptionsQuery(fn (): Builder => app(SectionPages::class)->linkableQuery()),
            ])
            ->recordActions([
                DetachAction::make()
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage()),
            ])
            ->toolbarActions([
                DetachBulkAction::make()
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage()),
            ]);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        return self::canManage();
    }
}
