<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Assets\Schemas\AssetForm;
use App\Models\Asset;
use App\Models\SiteSetting;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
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
 * Organisation-wide details for the website: site name, logo, accent colours,
 * homepage subtitle, highlights, banner image, footer copyright text and favicon.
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
                Section::make('Identity')
                    ->description('Shown in the top-left corner of every page, in the footer and in browser tab titles.')
                    ->schema([
                        TextInput::make('site_name')
                            ->label('Site name')
                            ->maxLength(100)
                            ->helperText('Your organisation\'s name. It links to the homepage from the top-left corner.'),

                        static::imageSelect('logo_asset_id', 'logo')
                            ->label('Logo')
                            ->helperText('Optional image shown before the site name. A square or wide PNG/SVG with a transparent background works best.'),
                    ]),

                Section::make('Colours')
                    ->description('Accent colour for the footer and the glow in the homepage banner. The website follows each visitor\'s light or dark mode, so set a colour for both. Leave blank to use the default purple.')
                    ->columns(2)
                    ->schema([
                        ColorPicker::make('accent_color')
                            ->label('Accent colour (light mode)')
                            ->hex()
                            ->regex(SiteSetting::HEX_COLOR_PATTERN)
                            ->validationMessages(['regex' => 'Use a hex colour like #4b1d3f.'])
                            ->placeholder('#4b1d3f'),

                        ColorPicker::make('accent_color_dark')
                            ->label('Accent colour (dark mode)')
                            ->hex()
                            ->regex(SiteSetting::HEX_COLOR_PATTERN)
                            ->validationMessages(['regex' => 'Use a hex colour like #2e1128.'])
                            ->placeholder('#2e1128')
                            ->helperText('Usually a deeper shade of the light-mode colour.'),
                    ]),

                Section::make('Homepage')
                    ->description('Shown at the top of the homepage.')
                    ->schema([
                        TextInput::make('subtitle')
                            ->maxLength(255)
                            ->helperText('A short tagline under the homepage title, e.g. "Serving our community since 1990".'),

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

                Section::make('Footer')
                    ->description('Shown at the bottom of every page.')
                    ->schema([
                        TextInput::make('footer_text')
                            ->label('Copyright text')
                            ->maxLength(255)
                            ->placeholder('All rights reserved.')
                            ->helperText('Appears after "©" and the current year, which update automatically. Leave blank to show the site name followed by "All rights reserved."'),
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
