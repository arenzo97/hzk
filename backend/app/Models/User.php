<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\PortalRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Fail closed: an unknown panel admits nobody. What a user can do inside
        // the admin panel is then controlled by Shield policies.
        return match ($panel->getId()) {
            'admin' => $this->hasHzkRole(),
            'portal' => $this->portalSections()->active()->exists() || $this->can('ViewAll:PortalSection') || $this->can('ManageAllMembers:PortalSection') || $this->can('Manage:CalendarEntry'),
            default => false,
        };
    }

    public function hasHzkRole(): bool
    {
        return $this->roles()->exists();
    }

    public function socialiteUsers(): HasMany
    {
        return $this->hasMany(SocialiteUser::class);
    }

    /** Who this account serves as in sections; created on demand (People::forUser). */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** Memberships belong to the person, so this goes through person_id. */
    public function portalSections(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'portal_section_person', 'person_id', 'portal_section_id', 'person_id')
            ->using(PortalMembership::class)
            ->withPivot('role', 'tags', 'invited_by')
            ->withTimestamps();
    }

    public function portalRoleIn(PortalSection $section): ?PortalRole
    {
        return $this->portalSections()->whereKey($section->getKey())->first()?->pivot->role;
    }

    public function hasPassword(): bool
    {
        return filled($this->getAuthPassword());
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes) => "{$attributes['first_name']} {$attributes['last_name']}",
        );
    }
}
