<?php

namespace App\Models;

use Database\Factories\PersonFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Someone who serves in a section, with or without an account. Signing in lives on
 * users; a user is linked to at most one person through users.person_id.
 */
class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory;

    protected $fillable = ['first_name', 'last_name', 'email', 'phone', 'created_by'];

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'portal_section_person')
            ->using(PortalMembership::class)
            ->withPivot('role', 'tags', 'invited_by')
            ->withTimestamps();
    }

    /**
     * Profile picture URL, or null to show initials. Hook for a later Microsoft 365 photo sync.
     */
    public function avatarUrl(): ?string
    {
        return null;
    }

    public function hasAccount(): bool
    {
        return $this->user()->exists();
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes) => "{$attributes['first_name']} {$attributes['last_name']}",
        );
    }
}
