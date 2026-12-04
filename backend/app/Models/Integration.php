<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Integration extends Model
{
    protected $fillable = [
        'key',
        'enabled',
        'credentials',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'credentials' => 'encrypted:array',
            'settings' => 'array',
        ];
    }

    public static function for(string $key): self
    {
        return static::firstOrNew(['key' => $key], [
            'enabled' => false,
            'credentials' => [],
            'settings' => [],
        ]);
    }
}
