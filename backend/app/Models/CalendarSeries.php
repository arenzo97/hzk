<?php

namespace App\Models;

use Database\Factories\CalendarSeriesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarSeries extends Model
{
    /** @use HasFactory<CalendarSeriesFactory> */
    use HasFactory;

    protected $table = 'calendar_series';

    protected $fillable = ['title', 'venue', 'starts_at', 'ends_at', 'rule', 'starts_on', 'until', 'generated_until', 'owner_section_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'rule' => 'array',
            'starts_on' => 'date',
            'until' => 'date',
            'generated_until' => 'date',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CalendarEntry::class, 'calendar_series_id');
    }

    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'calendar_series_section', 'calendar_series_id', 'portal_section_id');
    }

    public function ownerSection(): BelongsTo
    {
        return $this->belongsTo(PortalSection::class, 'owner_section_id');
    }
}
