<?php

namespace App\Models;

use DutchCodingCompany\FilamentSocialite\Models\Contracts\FilamentSocialiteUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;

class SocialiteUser extends Model implements FilamentSocialiteUser
{
    protected $table = 'socialite_users';

    protected $fillable = [
        'user_id',
        'provider',
        'provider_id',
        'tenant_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getUser(): Authenticatable
    {
        return $this->user;
    }

    public static function findForProvider(string $provider, SocialiteUserContract $oauthUser): ?self
    {
        return static::query()
            ->where('provider', $provider)
            ->where('provider_id', $oauthUser->getId())
            ->where(fn (Builder $query) => static::scopeTenant($query, static::tenantId($oauthUser)))
            ->first();
    }

    public static function createForProvider(string $provider, SocialiteUserContract $oauthUser, Authenticatable $user): self
    {
        return static::create([
            'user_id' => $user->getAuthIdentifier(),
            'provider' => $provider,
            'provider_id' => $oauthUser->getId(),
            'tenant_id' => static::tenantId($oauthUser),
        ]);
    }

    protected static function tenantId(SocialiteUserContract $oauthUser): ?string
    {
        return $oauthUser->getRaw()['tid'] ?? null;
    }

    protected static function scopeTenant(Builder $query, ?string $tenantId): Builder
    {
        return $tenantId === null
            ? $query->whereNull('tenant_id')
            : $query->where('tenant_id', $tenantId);
    }
}
