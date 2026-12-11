<?php

namespace App\Support;

/**
 * The Heroicons outline set bundled with Filament (blade-ui-kit/blade-heroicons),
 * used for featured link and homepage quick link icons.
 */
class Heroicons
{
    private const PREFIX = 'heroicon-o-';

    public static function exists(?string $name): bool
    {
        $file = self::file($name);

        return $file !== null && is_file($file);
    }

    /** @param  array<string, string|int>  $attributes */
    public static function svg(?string $name, string $class = '', array $attributes = []): ?string
    {
        return self::exists($name) ? svg($name, $class, $attributes)->toHtml() : null;
    }

    /**
     * Outline icons whose readable name contains the query, as HTML option labels.
     *
     * @return array<string, string> icon name => option label HTML
     */
    public static function search(string $query, int $limit = 50): array
    {
        $query = strtolower(trim($query));

        return collect(self::names())
            ->filter(fn (string $name) => $query === '' || str_contains(strtolower(self::label($name)), $query))
            ->take($limit)
            ->mapWithKeys(fn (string $name) => [$name => self::optionLabel($name)])
            ->all();
    }

    /**
     * Option label HTML: the icon followed by its readable name. The icon is sized with
     * attributes, not utility classes: the admin's compiled CSS doesn't include them, and an
     * unsized SVG stretches to fill the select.
     */
    public static function optionLabel(string $name): string
    {
        return self::svg($name, '', [
            'width' => 20,
            'height' => 20,
            'style' => 'display:inline-block;vertical-align:middle;margin-inline-end:0.375rem;flex-shrink:0',
        ]).e(self::label($name));
    }

    /** "heroicon-o-academic-cap" → "Academic cap". */
    public static function label(string $name): string
    {
        return ucfirst(str_replace('-', ' ', substr($name, strlen(self::PREFIX))));
    }

    /** @return list<string> */
    private static function names(): array
    {
        return once(fn () => collect(glob(self::directory().'/o-*.svg'))
            ->map(fn (string $file) => self::PREFIX.substr(basename($file, '.svg'), 2))
            ->sort()
            ->values()
            ->all());
    }

    private static function file(?string $name): ?string
    {
        if ($name === null || ! preg_match('/^'.self::PREFIX.'([a-z0-9]+(?:-[a-z0-9]+)*)$/', $name, $match)) {
            return null;
        }

        return self::directory().'/o-'.$match[1].'.svg';
    }

    private static function directory(): string
    {
        return base_path('vendor/blade-ui-kit/blade-heroicons/resources/svg');
    }
}
