<?php

namespace App\Models;

use App\Enums\AvailabilityStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RotaAvailability extends Model
{
    protected $fillable = ['rota_date_id', 'user_id', 'status'];

    protected function casts(): array
    {
        return [
            'status' => AvailabilityStatus::class,
        ];
    }

    public function date(): BelongsTo
    {
        return $this->belongsTo(RotaDate::class, 'rota_date_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
