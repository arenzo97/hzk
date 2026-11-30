<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Embed code (video, map, form...) that can be shown on one or more pages.
 *
 * The code is output as-is on the public site, so anyone who can edit embeds
 * can put any HTML or script on the pages that use them.
 */
class Embed extends Model
{
    protected $fillable = [
        'title',
        'code',
    ];

    /**
     * Shape exposed by the public API.
     */
    protected $visible = [
        'id',
        'title',
        'code',
    ];

    public function pages(): HasMany
    {
        return $this->hasMany(Page::class);
    }
}
