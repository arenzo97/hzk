<?php

namespace App\Portal;

use App\Models\SiteSetting;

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
