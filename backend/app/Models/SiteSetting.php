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

    protected $fillable = [
        'site_name',
        'logo_asset_id',
        'subtitle',
        'highlights',
        'footer_text',
        'accent_color',
        'accent_color_dark',
        'banner_asset_id',
        'favicon_asset_id',
    ];

    protected $casts = [
        'highlights' => 'array',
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
