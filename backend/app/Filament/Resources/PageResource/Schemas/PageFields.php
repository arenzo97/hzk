<?php

namespace App\Filament\Resources\PageResource\Schemas;

use App\Models\Page;
use App\Models\Redirect;
use Closure;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

/**
 * Fields shared by top-level pages and collection entries.
 */
class PageFields
{
    public static function title(): TextInput
    {
        return TextInput::make('title')
            ->required()
            ->maxLength(255)
            ->live(onBlur: true)
            ->afterStateUpdated(fn ($state, callable $set) => $set('slug', Str::slug($state)));
    }

    /**
     * Slug unique among its siblings, and not shadowed by a redirect.
     *
     * @param  Closure(): ?Page  $parent  resolves the collection page, or null for top-level pages
     */
    public static function slug(Closure $parent): TextInput
    {
        return TextInput::make('slug')
            ->required()
            ->maxLength(255)
            ->alphaDash()
            ->unique(
                ignoreRecord: true,
                modifyRuleUsing: function (Unique $rule, $livewire) use ($parent) {
                    $parentPage = $parent($livewire);

                    return $parentPage
                        ? $rule->where('parent_id', $parentPage->getKey())
                        : $rule->whereNull('parent_id');
                },
            )
            ->rules([
                fn ($livewire): Closure => function (string $attribute, $value, Closure $fail) use ($parent, $livewire) {
                    $parentPage = $parent($livewire);

                    if (! $parentPage && Redirect::isReservedPath('/'.$value)) {
                        $fail(strtolower((string) $value) === 'documents'
                            ? 'This address is reserved for files.'
                            : 'This address is reserved.');

                        return;
                    }

                    $path = ($parentPage ? '/'.$parentPage->slug : '').'/'.ltrim((string) $value, '/');

                    if (Redirect::where('source_path', Redirect::normalisePath($path))->exists()) {
                        $fail("A redirect already uses {$path}. Remove the redirect or pick another slug.");
                    }
                },
            ]);
    }

    public static function content(): RichEditor
    {
        return RichEditor::make('content')
            ->fileAttachmentsDirectory('pages')
            ->fileAttachmentsDisk('public')
            ->fileAttachmentsMaxSize(config('assets.max_upload_mb') * 1024);
    }
}
