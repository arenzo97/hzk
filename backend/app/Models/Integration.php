<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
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
            'mail_last_success_at' => 'datetime',
            'mail_last_failure_at' => 'datetime',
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

    public function secretExpiresSoon(): bool
    {
        $expires = $this->safeCredentials()['secret_expires_at'] ?? null;

        if (! is_string($expires) || $expires === '') {
            return false;
        }

        try {
            return Carbon::parse($expires)->lte(now()->addDays(30)->endOfDay());
        } catch (InvalidFormatException) {
            return false;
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
