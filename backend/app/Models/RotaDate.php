<?php

namespace App\Models;

use Database\Factories\RotaDateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RotaDate extends Model
{
    /** @use HasFactory<RotaDateFactory> */
    use HasFactory;

    protected $fillable = ['rota_id', 'date', 'label', 'notes', 'completed_at'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    public function rota(): BelongsTo
    {
        return $this->belongsTo(Rota::class);
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(RotaAvailability::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RotaAssignment::class);
    }
}
