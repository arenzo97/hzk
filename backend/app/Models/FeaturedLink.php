<?php

namespace App\Models;

use App\Support\Heroicons;
use Illuminate\Database\Eloquent\Model;

class FeaturedLink extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'name',
        'label',
        'url',
        'sort',
        'icon',
        'badge',
    ];

    protected $casts = [
        'sort' => 'integer',
    ];

    protected $appends = ['icon_svg'];

    public function getIconSvgAttribute(): ?string
    {
        return Heroicons::svg($this->icon);
    }
}
