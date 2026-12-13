<?php

namespace App\Filament\Resources\PortalSections\Schemas;

use App\Rules\Heroicon;
use App\Support\Heroicons;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class PortalSectionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (string $operation, ?string $state, Set $set): void {
                        if ($operation === 'create') {
                            $set('slug', Str::slug((string) $state));
                        }
                    }),
                TextInput::make('slug')
                    ->required()
                    ->maxLength(255)
                    ->alphaDash()
                    ->unique(ignoreRecord: true),
                Textarea::make('description')
                    ->rows(3)
                    ->columnSpanFull(),
                Select::make('icon')
                    ->nullable()
                    ->searchable()
                    ->allowHtml()
                    ->placeholder('No icon')
                    ->getSearchResultsUsing(fn (string $search): array => Heroicons::search($search))
                    ->getOptionLabelUsing(fn (?string $value): ?string => Heroicons::exists($value) ? Heroicons::optionLabel($value) : null)
                    ->rule(new Heroicon)
                    ->helperText('Optional. Search by name, e.g. "calendar" or "heart".'),
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
            ]);
    }
}
