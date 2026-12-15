<?php

namespace App\Models;

use App\Enums\CalendarEntryType;
use App\Portal\PortalTime;
use Database\Factories\CalendarEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CalendarEntry extends Model
{
    /** @use HasFactory<CalendarEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'calendar_series_id', 'is_detached', 'type', 'date', 'starts_at', 'ends_at',
        'title', 'venue', 'owner_section_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => CalendarEntryType::class,
            'date' => 'date',
            'is_detached' => 'boolean',
        ];
    }

    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'calendar_entry_section', 'calendar_entry_id', 'portal_section_id');
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(CalendarSeries::class, 'calendar_series_id');
    }

    public function ownerSection(): BelongsTo
    {
        return $this->belongsTo(PortalSection::class, 'owner_section_id');
    }

    /** Made by a Manage calendar holder rather than a team. */
    public function isCentral(): bool
    {
        return $this->owner_section_id === null;
    }

    public function isPast(): bool
    {
        return $this->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d');
    }
}
