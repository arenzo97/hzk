<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RotaAssignment extends Model
{
    protected $fillable = ['rota_date_id', 'user_id', 'rota_role_id'];

    public function date(): BelongsTo
    {
        return $this->belongsTo(RotaDate::class, 'rota_date_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(RotaRole::class, 'rota_role_id');
    }
}
