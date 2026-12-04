<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Redirect extends Model
{
    /**
     * Path prefixes that must never be captured by a redirect.
     */
    public const RESERVED_PREFIXES = ['/admin', '/api', '/livewire', '/storage', '/filament', '/documents'];

    protected $fillable = [
        'source_path',
        'destination_url',
        'status_code',
        'label',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'status_code' => 'integer',
        'is_active' => 'boolean',
        'hits' => 'integer',
        'last_hit_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Redirect $redirect) {
            if (is_null($redirect->created_by) && auth()->check()) {
                $redirect->created_by = auth()->id();
            }
        });

        static::saving(function (Redirect $redirect) {
            $redirect->source_path = static::normalisePath($redirect->source_path);
        });
    }

    /**
     * Normalise a path to the canonical form stored in the database:
     * leading slash, no trailing slash, lowercase, no query string.
     * e.g. "Connect/" -> "/connect"
     */
    public static function normalisePath(?string $path): string
    {
        $path = strtok(trim((string) $path), '?#') ?: '';
        $path = '/'.trim($path, '/');

        return strtolower($path);
    }

    /**
     * Whether the path collides with a route the platform itself owns.
     */
    public static function isReservedPath(string $path): bool
    {
        $path = static::normalisePath($path);

        foreach (static::RESERVED_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recordHit(): void
    {
        $this->newQuery()
            ->whereKey($this->getKey())
            ->update([
                'hits' => \DB::raw('hits + 1'),
                'last_hit_at' => now(),
            ]);
    }
}
