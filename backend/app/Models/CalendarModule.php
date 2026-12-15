<?php

namespace App\Models;

use App\Enums\CalendarModuleKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarModule extends Model
{
    protected $fillable = ['portal_section_id', 'kind', 'name', 'sort'];

    protected function casts(): array
    {
        return ['kind' => CalendarModuleKind::class, 'sort' => 'integer'];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(PortalSection::class, 'portal_section_id');
    }

    public function sharedWith(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'calendar_module_shares', 'calendar_module_id', 'portal_section_id');
    }

    public function texts(): HasMany
    {
        return $this->hasMany(CalendarText::class);
    }
}
