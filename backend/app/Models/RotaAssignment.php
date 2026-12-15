<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RotaAssignment extends Model
{
    protected $fillable = ['rota_date_id', 'person_id', 'rota_role_id', 'note'];

    public function date(): BelongsTo
    {
        return $this->belongsTo(RotaDate::class, 'rota_date_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(RotaRole::class, 'rota_role_id');
    }
}
