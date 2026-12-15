<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RotaPublishedAssignment extends Model
{
    protected $fillable = [
        'rota_id', 'person_id', 'person_name', 'rota_date_id', 'rota_role_id', 'calendar_entry_id',
        'date', 'label', 'role_name', 'role_sort', 'note',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'role_sort' => 'integer',
        ];
    }

    public function rota(): BelongsTo
    {
        return $this->belongsTo(Rota::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
