<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Assets\Schemas\AssetForm;
use App\Models\Asset;
use App\Models\SiteSetting;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Organisation-wide details for the website: homepage subtitle, highlights,
 * banner image and favicon.
 */
class SiteSettings extends Page
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Site settings';

    protected static ?string $title = 'Site settings';

    protected static ?string $slug = 'site-settings';

    protected static ?int $navigationSort = 1;

    public SiteSetting $settings;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->settings = SiteSetting::current();

        $this->form->fill($this->settings->only($this->settings->getFillable()));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->model($this->settings)
            ->operation('edit')
            ->statePath('data')
            ->components([
                Section::make('Homepage')
                    ->description('Shown at the top of the homepage.')
                    ->schema([
                        TextInput::make('subtitle')
                            ->maxLength(255)
                            ->helperText('A short tagline under the homepage title, e.g. "A welcoming church in the heart of the city".'),

                        static::imageSelect('banner_asset_id', 'banner')
                            ->label('Banner image')
                            ->helperText('Background picture for the top of the homepage. A wide landscape photo works best.'),
                    ]),

                Section::make('Highlights')
                    ->description('Key facts about the organisation, shown as cards on the homepage.')
                    ->schema([
                        Repeater::make('highlights')
                            ->hiddenLabel()
                            ->schema([
                                TextInput::make('title')
                                    ->required()
                                    ->maxLength(100),
                                Textarea::make('description')
                                    ->rows(2)
                                    ->maxLength(500),
                            ])
                            ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                            ->maxItems(SiteSetting::MAX_HIGHLIGHTS)
                            ->reorderable()
                            ->collapsible()
                            ->defaultItems(0)
                            ->addActionLabel('Add highlight'),
                    ]),

                Section::make('Browser')
                    ->schema([
                        static::imageSelect('favicon_asset_id', 'favicon')
                            ->label('Favicon')
                            ->helperText('The small icon in the browser tab. Use a square PNG or ICO image, at least 32×32 pixels.'),
                    ]),
            ]);
    }

    /**
     * Pick an image from Files & media, or upload a new one.
     */
    protected static function imageSelect(string $name, string $relationship): Select
    {
        return Select::make($name)
            ->relationship(
                $relationship,
                'title',
                fn (Builder $query) => $query->where('mime_type', 'like', 'image/%'),
            )
            ->searchable()
            ->preload()
            ->createOptionForm(AssetForm::fields(imagesOnly: true))
            ->createOptionModalHeading('Upload a new image')
            ->createOptionAction(fn (Action $action) => $action
                ->visible(fn (): bool => (bool) auth()->user()?->can('create', Asset::class)));
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save settings')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ])->key('form-actions'),
                    ]),
            ]);
    }

    public function save(): void
    {
        $this->settings->update($this->form->getState());

        Notification::make()
            ->success()
            ->title('Settings saved')
            ->send();
    }
}
