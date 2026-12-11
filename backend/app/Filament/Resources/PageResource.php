<?php

namespace App\Filament\Resources;

use App\Enums\PageTypesEnum;
use App\Filament\Resources\Assets\Schemas\AssetForm;
use App\Filament\Resources\Embeds\Schemas\EmbedForm;
use App\Filament\Resources\PageResource\Pages;
use App\Filament\Resources\PageResource\RelationManagers\EntriesRelationManager;
use App\Filament\Resources\PageResource\Schemas\PageFields;
use App\Integrations\Facebook\FacebookIntegration;
use App\Models\Embed;
use App\Models\FacebookPage;
use App\Models\Page;
use App\Rules\Heroicon;
use App\Rules\LinkUrl;
use App\Support\Heroicons;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

class PageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static string|UnitEnum|null $navigationGroup = 'Website';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationLabel = 'Pages';

    /**
     * Top-level pages only; collection entries are managed under their collection page.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->topLevel();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Details')
                    ->columns(2)
                    ->schema([
                        PageFields::title(),

                        PageFields::slug(fn () => null),

                        ToggleButtons::make('homepage')
                            ->label('Homepage')
                            ->boolean()
                            ->grouped()
                            ->options([
                                false => 'No',
                                true => 'Yes',
                            ])
                            ->live()
                            ->default(false),
                    ]),

                Section::make('Page options')
                    ->columns(2)
                    ->visible(fn (Get $get) => $get('homepage') == false)
                    ->schema([
                        ToggleButtons::make('type')
                            ->label('Type')
                            ->inline()
                            ->live()
                            ->disabled(fn (?Page $record): bool => (bool) $record?->hasEntries())
                            ->helperText(fn (?Page $record): ?string => $record?->hasEntries()
                                ? 'This collection has posts, so its type is locked.'
                                : null)
                            ->icons(collect(PageTypesEnum::cases())->mapWithKeys(function ($case) {
                                return [$case->value => $case->icon()];
                            }))
                            ->options(collect(PageTypesEnum::cases())->mapWithKeys(function ($case) {
                                return [$case->value => $case->title()];
                            }))
                            ->default(PageTypesEnum::BASIC->value),

                        ToggleButtons::make('nav_show')
                            ->label('Show in menu')
                            ->boolean()
                            ->grouped()
                            ->helperText('Hidden pages are still reachable by their link.')
                            ->default(true),
                    ]),

                self::featuredLinksSection(),

                PageFields::content()
                    ->label(fn (Get $get) => $get('type') === PageTypesEnum::COLLECTION->value ? 'Collection Intro Text' : 'Page Content'),

                Section::make('Banner')
                    ->description('Picture behind the page title. Overrides the site banner from Site settings for this page only, and shows even if the site banner is set to the homepage only.')
                    ->collapsible()
                    ->schema([
                        AssetForm::imageSelect('banner_asset_id', 'banner')
                            ->label('Banner image')
                            ->placeholder('Use the site banner')
                            ->helperText('Leave empty to use the site banner settings. A wide landscape photo works best.'),
                    ]),

                Section::make('Embed')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('embed', Page::class))
                    ->description('Video, map, form or other embed shown below the page content. The same embed can be used on several pages.')
                    ->collapsible()
                    ->schema([
                        Select::make('embed_id')
                            ->label('Embed')
                            ->relationship('embed', 'title')
                            ->searchable()
                            ->preload()
                            ->placeholder('No embed')
                            ->createOptionForm(fn (): ?array => auth()->user()?->can('create', Embed::class)
                                ? EmbedForm::fields()
                                : null)
                            ->createOptionModalHeading('Add a new embed'),
                    ]),

                Section::make('Facebook posts')
                    ->visible(fn (?Page $record): bool => app(FacebookIntegration::class)->isOn() || filled($record?->facebook_page_id))
                    ->description('Show the latest posts from one of your Facebook Pages below the page content.')
                    ->collapsible()
                    ->schema([
                        Select::make('facebook_page_id')
                            ->label('Facebook Page')
                            ->options(fn (?Page $record): array => static::facebookPageOptions($record))
                            ->in(fn (?Page $record): array => array_keys(static::facebookPageOptions($record)))
                            ->placeholder('No Facebook posts')
                            ->helperText('Shows the latest posts from this Facebook Page below the page content.'),

                        TextInput::make('facebook_heading')
                            ->label('Section heading')
                            ->maxLength(120)
                            ->nullable()
                            ->placeholder('Latest from <Facebook Page label>')
                            ->helperText('Leave blank to use "Latest from" and the Facebook Page\'s label.')
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? trim($state) : null),
                    ]),

                Section::make('Attachments')
                    ->description('Pictures, files and documents listed at the bottom of the page.')
                    ->collapsible()
                    ->schema([
                        Select::make('assets')
                            ->label('Files & media')
                            ->relationship('assets', 'title')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->createOptionForm(AssetForm::fields())
                            ->createOptionModalHeading('Upload a new file'),
                    ]),
            ])
            ->columns(1);
    }

    /**
     * @return array<int, string>
     */
    protected static function facebookPageOptions(?Page $record): array
    {
        // isAvailable() (not the scope) so Pages whose token can't be decrypted are left out.
        $options = FacebookPage::available()->get()
            ->filter(fn (FacebookPage $page): bool => $page->isAvailable())
            ->sortBy(fn (FacebookPage $page): string => mb_strtolower($page->displayLabel()))
            ->mapWithKeys(fn (FacebookPage $page): array => [$page->id => $page->displayLabel()])
            ->all();

        // Keep the linked Page selectable so it shows up (and can be cleared) even if disconnected.
        $linked = $record?->facebookPage;
        if ($linked && ! array_key_exists($linked->id, $options)) {
            $options[$linked->id] = $linked->displayLabel().' (not connected)';
        }

        return $options;
    }

    public const FEATURED_LINKS_HOMEPAGE_MAX = 8;

    /**
     * Featured links on feature pages; shown as "Quick links" (an icon dock under the banner) on the homepage.
     */
    private static function featuredLinksSection(): Section
    {
        $linkFields = fn (): array => [
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->label('Identifier (Admin)'),
            TextInput::make('label')
                ->nullable()
                ->label('Public Label'),
            TextInput::make('url')
                ->nullable()
                ->rule(new LinkUrl)
                ->helperText('A page on this site (e.g. /events), a full web address, or a mailto: / tel: link.')
                ->label('URL'),
            Select::make('icon')
                ->nullable()
                ->searchable()
                ->allowHtml()
                ->placeholder('No icon')
                ->getSearchResultsUsing(fn (string $search): array => Heroicons::search($search))
                ->getOptionLabelUsing(fn (?string $value): ?string => Heroicons::exists($value) ? Heroicons::optionLabel($value) : null)
                ->rule(new Heroicon)
                ->helperText('Optional. Search by name, e.g. "calendar" or "heart".')
                ->label('Icon'),
        ];

        return Section::make(fn (Get $get): string => $get('homepage') ? 'Quick links' : 'Featured links')
            ->description(fn (Get $get): ?string => $get('homepage')
                ? 'Shown as icon shortcuts at the bottom of the homepage banner.'
                : null)
            ->visible(fn (Get $get): bool => (bool) $get('homepage') || $get('type') === PageTypesEnum::FEATURE->value)
            ->schema([
                Repeater::make('featured_links')
                    ->relationship('featuredLinks')
                    ->hiddenLabel()
                    ->orderColumn('sort')
                    ->maxItems(fn (Get $get): ?int => $get('homepage') ? self::FEATURED_LINKS_HOMEPAGE_MAX : null)
                    ->itemLabel(fn (array $state): Htmlable|string => Heroicons::exists($state['icon'] ?? null)
                        ? new HtmlString(Heroicons::optionLabel($state['icon']).' '.e($state['name'] ?? ''))
                        : ($state['name'] ?? 'New link'))
                    ->collapsible()
                    ->cloneable()
                    ->reorderable()
                    ->addable(true)
                    ->deletable(true)
                    ->schema([
                        Fieldset::make()
                            ->schema([
                                TextInput::make('label')
                                    ->readonly()
                                    ->label(false)
                                    ->prefixIcon('heroicon-o-eye'),
                                TextInput::make('url')
                                    ->readonly()
                                    ->rule(new LinkUrl)
                                    ->label(false)
                                    ->prefixIcon('heroicon-o-globe-alt'),
                                Hidden::make('icon')
                                    ->rule(new Heroicon),
                                TextInput::make('name')
                                    ->live()
                                    ->helperText('Link identifier (Click "Edit" to change all fields)')
                                    ->readOnly()
                                    ->default(fn (Get $get) => $get('label') ?? $get('name'))
                                    ->hiddenLabel()
                                    ->suffixAction(
                                        Action::make('editItemDetails')
                                            ->label('Edit details')
                                            ->icon('heroicon-o-pencil')
                                            ->color('info')
                                            ->disabled(fn (string $operation): bool => $operation === 'view')
                                            ->modalHeading(fn (Get $get): string => 'Edit link: '.($get('label') ?? $get('name') ?? 'New Link'))
                                            ->form($linkFields)
                                            ->fillForm(fn (Get $get): array => [
                                                'name' => $get('name'),
                                                'label' => $get('label'),
                                                'url' => $get('url'),
                                                'icon' => $get('icon'),
                                            ])
                                            ->action(function (array $data, Set $set): void {
                                                $set('name', $data['name']);
                                                $set('label', $data['label']);
                                                $set('url', $data['url']);
                                                $set('icon', $data['icon'] ?? null);
                                            })
                                            ->slideOver()
                                    )->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->defaultSort('sort')
            ->columns([
                IconColumn::make('type')
                    ->color(fn ($record): string => $record->homepage === true ? 'primary' : '')
                    ->icon(fn (?PageTypesEnum $state, $record): string => $record->homepage === true
                        ? 'heroicon-o-star'
                        : ($state?->icon() ?? 'heroicon-o-question-mark-circle')
                    ),
                TextColumn::make('title')->label('Title')->searchable(),
                TextColumn::make('slug')->label('Slug')->searchable(),
                TextColumn::make('entries_count')
                    ->counts('entries')
                    ->label('Posts')
                    ->formatStateUsing(fn (int $state, Page $record) => $record->isCollection() ? $state : null),
                TextColumn::make('author.name')
                    ->label('Author')
                    ->sortable()
                    ->searchable(),
                IconColumn::make('published')
                    ->label('Published')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle')
                    ->trueColor('success')
                    ->falseColor('danger')
                    ->tooltip(fn (bool $state) => $state ? 'Published' : 'Draft'),
                IconColumn::make('nav_show')
                    ->label('In menu')
                    ->boolean()
                    ->trueIcon('heroicon-o-eye')
                    ->falseIcon('heroicon-o-eye-slash')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->tooltip(fn (bool $state) => $state ? 'Shown in menu' : 'Link only'),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->disabled(fn (Page $record): bool => $record->hasEntries())
                    ->tooltip(fn (Page $record): ?string => $record->hasEntries() ? 'Delete its posts first' : null),
            ])
            ->toolbarActions([
                BulkAction::make('delete')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        [$blocked, $deletable] = $records->partition(fn (Page $page) => $page->hasEntries());

                        $deletable->each->delete();

                        if ($blocked->isNotEmpty()) {
                            Notification::make()
                                ->warning()
                                ->title('Some pages were not deleted')
                                ->body('These collections still have posts: '.$blocked->pluck('title')->join(', '))
                                ->send();
                        }
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            EntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPages::route('/'),
            'create' => Pages\CreatePage::route('/create'),
            'view' => Pages\ViewPage::route('/{record}'),
            'edit' => Pages\EditPage::route('/{record}/edit'),
        ];
    }
}
