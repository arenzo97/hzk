<?php

namespace App\Models;

use App\Portal\PortalTime;
use Carbon\CarbonInterface;
use Database\Factories\RotaDateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A rota's link to a calendar entry. Its date and label read through to the entry, which is always loaded. */
class RotaDate extends Model
{
    /** @use HasFactory<RotaDateFactory> */
    use HasFactory;

    protected $fillable = ['rota_id', 'calendar_entry_id', 'completed_at'];

    protected $with = ['entry'];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function rota(): BelongsTo
    {
        return $this->belongsTo(Rota::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CalendarEntry::class, 'calendar_entry_id');
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(RotaAvailability::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RotaAssignment::class);
    }

    /** @return Attribute<?CarbonInterface, never> */
    protected function date(): Attribute
    {
        return Attribute::get(fn (): ?CarbonInterface => $this->entry?->date);
    }

    /** @return Attribute<?string, never> */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->entry?->title);
    }

    public function isPast(): bool
    {
        return $this->date === null || $this->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d');
    }

    /** Rota dates whose entry is on or after $ymd. */
    public function scopeFrom(Builder $query, string $ymd): void
    {
        $query->whereHas('entry', fn (Builder $q) => $q->whereDate('date', '>=', $ymd));
    }

    /** Rota dates whose entry is before $ymd. */
    public function scopeBefore(Builder $query, string $ymd): void
    {
        $query->whereHas('entry', fn (Builder $q) => $q->whereDate('date', '<', $ymd));
    }

    /** By entry date, then start time (all-day first), then id. */
    public function scopeOrdered(Builder $query): void
    {
        $entry = fn (string $column) => CalendarEntry::query()
            ->select(DB::raw($column))
            ->whereColumn('calendar_entries.id', 'rota_dates.calendar_entry_id');

        $query->orderBy($entry('date'))
            ->orderBy($entry("coalesce(starts_at, '00:00:00')"))
            ->orderBy('rota_dates.id');
    }
}
