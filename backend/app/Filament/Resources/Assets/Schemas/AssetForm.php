<?php

namespace App\Filament\Resources\Assets\Schemas;

use App\Models\Asset;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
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
     * Upload + details fields, shared with the "upload new file" modals on other forms.
     *
     * @param  bool  $imagesOnly  restrict the upload to the image types in the allow-list
     * @return array<Component>
     */
    public static function fields(bool $imagesOnly = false): array
    {
        $maxMb = config('assets.max_upload_mb');
        $types = collect(config('assets.accepted_mime_types'))
            ->when($imagesOnly, fn ($types) => $types->filter(fn (string $type) => str_starts_with($type, 'image/')))
            ->values()
            ->all();
        $helper = $imagesOnly
            ? "JPG, PNG, GIF, WebP or ICO images. Up to {$maxMb}MB."
            : "Images, PDFs, Office documents, audio or MP4 video. Up to {$maxMb}MB.";

        return [
            FileUpload::make('file_path')
                ->label('File')
                ->required()
                ->disk(config('assets.disk'))
                ->directory(config('assets.directory'))
                ->visibility('public')
                ->maxSize($maxMb * 1024)
                ->acceptedFileTypes($types)
                ->storeFileNamesIn('original_name')
                ->downloadable()
                ->openable()
                ->helperText($helper)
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

    /**
     * Pick an image from Files & media for a belongs-to relationship, or upload a new one.
     */
    public static function imageSelect(string $name, string $relationship): Select
    {
        return Select::make($name)
            ->relationship(
                $relationship,
                'title',
                fn (Builder $query) => $query->where('mime_type', 'like', 'image/%'),
            )
            ->searchable()
            ->preload()
            ->createOptionForm(static::fields(imagesOnly: true))
            ->createOptionModalHeading('Upload a new image')
            ->createOptionAction(fn (Action $action) => $action
                ->visible(fn (): bool => (bool) auth()->user()?->can('create', Asset::class)));
    }
}
