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

    protected $fillable = [
        'subtitle',
        'highlights',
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

    public function banner(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'banner_asset_id');
    }

    public function favicon(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'favicon_asset_id');
    }
}
