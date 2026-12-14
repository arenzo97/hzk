<?php

namespace App\Models;

use App\Enums\AvailabilityMode;
use App\Enums\RotaStatus;
use App\Portal\Shares\PublicShares;
use Database\Factories\RotaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Rota extends Model
{
    /** @use HasFactory<RotaFactory> */
    use HasFactory;

    protected $fillable = [
        'portal_section_id', 'name', 'description', 'status', 'availability_open',
        'availability_mode', 'availability_requested_at', 'published_at', 'changes_published_at', 'announcement', 'published_announcement',
    ];

    protected function casts(): array
    {
        return [
            'status' => RotaStatus::class,
            'availability_open' => 'boolean',
            'availability_mode' => AvailabilityMode::class,
            'availability_requested_at' => 'datetime',
            'published_at' => 'datetime',
            'changes_published_at' => 'datetime',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(PortalSection::class, 'portal_section_id');
    }

    public function roles(): HasMany
    {
        return $this->hasMany(RotaRole::class)->orderBy('sort')->orderBy('id');
    }

    public function dates(): HasMany
    {
        return $this->hasMany(RotaDate::class)->ordered();
    }

    public function assignments(): HasManyThrough
    {
        return $this->hasManyThrough(RotaAssignment::class, RotaDate::class);
    }

    public function publishedAssignments(): HasMany
    {
        return $this->hasMany(RotaPublishedAssignment::class);
    }

    public function share(): MorphOne
    {
        return $this->morphOne(PublicShare::class, 'shareable')->where('kind', PublicShares::VIEW)->whereNull('revoked_at');
    }

    public function isPublished(): bool
    {
        return $this->status === RotaStatus::Published;
    }
}
