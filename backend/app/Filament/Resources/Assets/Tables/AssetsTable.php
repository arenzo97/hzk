<?php

namespace App\Filament\Resources\Assets\Tables;

use App\Models\Asset;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

class AssetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('pages:id,title')->withCount('pages'))
            ->columns([
                ImageColumn::make('preview')
                    ->label('')
                    ->disk(config('assets.disk'))
                    ->state(fn (Asset $record) => $record->isImage() ? $record->file_path : null)
                    ->square()
                    ->imageSize(40),
                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Asset $record) => $record->original_name),
                TextColumn::make('kind')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst($state))
                    ->icon(fn (string $state) => match ($state) {
                        'image' => 'heroicon-o-photo',
                        'audio' => 'heroicon-o-musical-note',
                        'video' => 'heroicon-o-film',
                        default => 'heroicon-o-document',
                    })
                    ->color('gray'),
                TextColumn::make('size')
                    ->formatStateUsing(fn (?int $state) => $state === null ? '–' : Number::fileSize($state, precision: 1))
                    ->sortable(),
                TextColumn::make('pages_count')
                    ->label('Pages')
                    ->badge()
                    ->tooltip(fn (Asset $record) => $record->pages->pluck('title')->join(', ') ?: 'Not linked to any page'),
                TextColumn::make('uploader.name')
                    ->label('Uploaded by')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Uploaded')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->options([
                        'image' => 'Images',
                        'document' => 'Documents',
                        'audio' => 'Audio',
                        'video' => 'Video',
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'image', 'audio', 'video' => $query->where('mime_type', 'like', $data['value'].'/%'),
                        'document' => $query->where(fn (Builder $q) => $q
                            ->whereNull('mime_type')
                            ->orWhere(fn (Builder $q) => $q
                                ->where('mime_type', 'not like', 'image/%')
                                ->where('mime_type', 'not like', 'audio/%')
                                ->where('mime_type', 'not like', 'video/%'))),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (Asset $record) => $record->url)
                    ->openUrlInNewTab(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
