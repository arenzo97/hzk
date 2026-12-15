<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PortalFaqTopic extends Model
{
    protected $fillable = ['title', 'body', 'sort', 'is_published'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_published' => 'boolean',
        ];
    }

    /** @param Builder<PortalFaqTopic> $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('is_published', true);
    }

    /** @param Builder<PortalFaqTopic> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('id');
    }
}
