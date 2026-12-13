<?php

namespace App\Models;

use Database\Factories\RotaRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RotaRole extends Model
{
    /** @use HasFactory<RotaRoleFactory> */
    use HasFactory;

    protected $fillable = ['rota_id', 'name', 'suggested_tags', 'sort'];

    protected function casts(): array
    {
        return [
            'suggested_tags' => 'array',
            'sort' => 'integer',
        ];
    }

    public function rota(): BelongsTo
    {
        return $this->belongsTo(Rota::class);
    }
}
