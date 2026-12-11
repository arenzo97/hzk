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

    public static function svg(?string $name, string $class = ''): ?string
    {
        return self::exists($name) ? svg($name, $class)->toHtml() : null;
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
