<?php

declare(strict_types=1);

namespace App\Filament\Resources\CalendarEntries\Tables;

use App\Models\PortalSection;
use App\Portal\PortalTime;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CalendarEntriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['sections', 'ownerSection']))
            ->defaultSort('date')
            ->columns([
                TextColumn::make('date')->date('D j M Y')->sortable(),
                TextColumn::make('time')->label('Time')
                    ->state(fn ($record): string => collect([$record->starts_at, $record->ends_at])->filter()->map(fn ($t) => substr((string) $t, 0, 5))->implode('–')),
                TextColumn::make('title')->searchable(),
                TextColumn::make('venue')->placeholder('-')->visibleFrom('md'),
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state): string => ucfirst($state->value))->visibleFrom('md'),
                TextColumn::make('teams')
                    ->state(fn ($record): string => $record->sections->pluck('name')->implode(', '))
                    ->placeholder('-')
                    ->visibleFrom('md'),
                IconColumn::make('calendar_series_id')->label('Series')->boolean()
                    ->state(fn ($record): bool => $record->calendar_series_id !== null)
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('section')->label('Team')
                    ->options(fn (): array => PortalSection::query()->ordered()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('sections', fn (Builder $q) => $q->where('portal_sections.id', $data['value']))
                        : $query),
                SelectFilter::make('type')->options(['event' => 'Event', 'holiday' => 'Holiday']),
                Filter::make('from')
                    ->schema([DatePicker::make('from')->label('From date')->native(false)->default(fn () => PortalTime::today()->format('Y-m-d'))])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['from'] ?? null) ? $query->whereDate('date', '>=', $data['from']) : $query),
            ]);
    }
}
