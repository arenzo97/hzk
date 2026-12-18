<?php

namespace App\Portal;

use App\Models\SiteSetting;
use Filament\Support\Colors\Color;

/**
 * Site-settings-driven branding for the portal panel. Every method reads lazily, so
 * changes in Site settings apply without a restart.
 */
class PortalBranding
{
    public static function primaryColor(): string
    {
        return SiteSetting::current()->accent_color ?: SiteSetting::DEFAULT_ACCENT_COLOR;
    }

    /** The palette shade the portal puts behind white text (selected tabs, toggles, the current step). */
    public const TEXT_ON_ACCENT_SHADE = 700;

    /**
     * WCAG contrast of white text on the portal's text-on-accent shade for an accent colour. Filament builds the panel
     * palette from the accent's hue at fixed lightness, so the shade stays dark enough whatever colour is picked:
     * this is the check behind that (and behind the Site settings helper text).
     */
    public static function textOnAccentContrast(string $accent): float
    {
        $shade = Color::generatePalette($accent)[self::TEXT_ON_ACCENT_SHADE];
        [$red, $green, $blue] = sscanf(str_replace(' ', '', Color::convertToRgb($shade)), 'rgb(%d,%d,%d)');
        $linear = fn (int $channel): float => ($c = $channel / 255) <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $luminance = 0.2126 * $linear($red) + 0.7152 * $linear($green) + 0.0722 * $linear($blue);

        return (1 + 0.05) / ($luminance + 0.05);
    }

    public static function siteName(): string
    {
        return SiteSetting::query()->oldest('id')->value('site_name') ?: config('app.name');
    }

    /** Public URL of the site logo, or null so the panel falls back to the brand name. */
    public static function logoUrl(): ?string
    {
        return SiteSetting::query()->oldest('id')->first()?->logo?->url;
    }

    /** The plain site favicon (the admin panel adds a gear badge; the portal does not). */
    public static function faviconUrl(): ?string
    {
        return SiteSetting::query()->oldest('id')->first()?->favicon?->url;
    }
}
