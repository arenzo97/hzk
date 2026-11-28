<?php

namespace App\Filament\Resources\Redirects\Schemas;

use App\Models\Page;
use App\Models\Redirect;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RedirectForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Redirect')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('source_path')
                            ->label('From path')
                            ->placeholder('/connect')
                            ->helperText('The path on this site that visitors type, e.g. /connect or /youth/signup.')
                            ->required()
                            ->maxLength(255)
                            ->dehydrateStateUsing(fn (?string $state) => Redirect::normalisePath($state))
                            ->rules([
                                fn (?Redirect $record): Closure => function (string $attribute, $value, Closure $fail) use ($record) {
                                    $path = Redirect::normalisePath($value);

                                    if ($path === '/') {
                                        $fail('The homepage cannot be redirected.');

                                        return;
                                    }

                                    if (! preg_match('#^(/[a-z0-9._~-]+)+$#', $path)) {
                                        $fail('Use only letters, numbers, dashes, dots and slashes.');

                                        return;
                                    }

                                    if (Redirect::isReservedPath($path)) {
                                        $fail("{$path} is reserved by the system and cannot be redirected.");

                                        return;
                                    }

                                    $taken = Redirect::query()
                                        ->where('source_path', $path)
                                        ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))
                                        ->exists();

                                    if ($taken) {
                                        $fail("A redirect for {$path} already exists.");

                                        return;
                                    }

                                    if (Page::where('slug', ltrim($path, '/'))->exists()) {
                                        $fail("A page already uses {$path}. Change the page's slug first, or pick another path.");
                                    }
                                },
                            ]),

                        TextInput::make('destination_url')
                            ->label('To URL')
                            ->placeholder('https://forms.example.com/connect')
                            ->helperText('A full URL (https://…) or a path on this site (/about).')
                            ->required()
                            ->maxLength(2048)
                            ->rules([
                                fn (): Closure => function (string $attribute, $value, Closure $fail) {
                                    $isPath = str_starts_with($value, '/') && ! str_starts_with($value, '//');
                                    $isUrl = filter_var($value, FILTER_VALIDATE_URL)
                                        && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);

                                    if (! $isPath && ! $isUrl) {
                                        $fail('Enter a full http(s) URL or a path starting with /.');
                                    }
                                },
                            ]),

                        ToggleButtons::make('status_code')
                            ->label('Type')
                            ->options([
                                302 => 'Temporary (302)',
                                301 => 'Permanent (301)',
                            ])
                            ->helperText('Use Temporary unless you are sure. Browsers cache Permanent redirects, so changing them later may not take effect for returning visitors.')
                            ->default(302)
                            ->grouped()
                            ->required(),

                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->inline(false),

                        TextInput::make('label')
                            ->label('Internal note')
                            ->placeholder('e.g. Printed on the autumn flyers')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
