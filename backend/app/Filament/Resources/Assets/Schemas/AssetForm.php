<?php

namespace App\Filament\Resources\Assets\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class AssetForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('File')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        ...static::fields(),

                        Select::make('pages')
                            ->label('Linked pages')
                            ->helperText('The file is listed under "Attachments" on these pages.')
                            ->relationship('pages', 'title')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Upload + details fields, shared with the "upload new file" modal on the page form.
     *
     * @return array<Component>
     */
    public static function fields(): array
    {
        $maxMb = config('assets.max_upload_mb');

        return [
            FileUpload::make('file_path')
                ->label('File')
                ->required()
                ->disk(config('assets.disk'))
                ->directory(config('assets.directory'))
                ->visibility('public')
                ->maxSize($maxMb * 1024)
                ->acceptedFileTypes(config('assets.accepted_mime_types'))
                ->storeFileNamesIn('original_name')
                ->downloadable()
                ->openable()
                ->helperText("Images, PDFs, Office documents, audio or MP4 video. Up to {$maxMb}MB.")
                ->live()
                ->afterStateUpdated(function ($state, Get $get, Set $set) {
                    $file = is_array($state) ? Arr::first($state) : $state;

                    if (blank($get('title')) && $file instanceof TemporaryUploadedFile) {
                        $set('title', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                    }
                })
                ->columnSpanFull(),

            TextInput::make('title')
                ->required()
                ->maxLength(255)
                ->helperText('Shown as the link text on the website.'),

            TextInput::make('alt_text')
                ->label('Alt text')
                ->maxLength(255)
                ->helperText('For images: describe the picture for people using screen readers.'),

            Textarea::make('description')
                ->rows(2)
                ->maxLength(1000)
                ->columnSpanFull(),
        ];
    }
}
