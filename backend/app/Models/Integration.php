<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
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

    /**
     * The stored credentials, or [] when they can't be decrypted (e.g. after APP_KEY was
     * rotated without APP_PREVIOUS_KEYS). Callers then treat the integration as unconfigured
     * instead of failing every panel request.
     *
     * @return array<string, mixed>
     */
    public function safeCredentials(): array
    {
        try {
            return (array) ($this->credentials ?? []);
        } catch (DecryptException) {
            return [];
        }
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
