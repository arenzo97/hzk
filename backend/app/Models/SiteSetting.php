<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Organisation-wide website settings. There is only ever one row; use current().
 */
class SiteSetting extends Model
{
    public const MAX_HIGHLIGHTS = 6;

    /** Six-digit hex colour, e.g. #4b1d3f. */
    public const HEX_COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    /** Website defaults when no accent is set; keep in sync with --color-accent in frontend/src/styles/global.css. */
    public const DEFAULT_ACCENT_COLOR = '#4b1d3f';

    public const DEFAULT_ACCENT_COLOR_DARK = '#2e1128';

    protected $fillable = [
        'site_name',
        'logo_asset_id',
        'subtitle',
        'highlights',
        'footer_text',
        'accent_color',
        'accent_color_dark',
        'banner_asset_id',
        'banner_on_all_pages',
        'favicon_asset_id',
    ];

    protected $casts = [
        'highlights' => 'array',
        'banner_on_all_pages' => 'boolean',
    ];

    public static function current(): static
    {
        return static::query()->oldest('id')->first() ?? static::create();
    }

    public function logo(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'logo_asset_id');
    }

    public function banner(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'banner_asset_id');
    }

    public function favicon(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'favicon_asset_id');
    }
}
