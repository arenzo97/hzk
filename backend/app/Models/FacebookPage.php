<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacebookPage extends Model
{
    use HasFactory;

    private const MAX_ERROR_LENGTH = 500;

    protected $fillable = [
        'graph_id',
        'name',
        'label',
        'link',
        'access_token',
        'last_fetched_at',
        'last_error',
    ];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'last_fetched_at' => 'datetime',
        ];
    }

    /**
     * The Page token, or null when it is empty or can't be decrypted (e.g. after APP_KEY
     * was rotated without APP_PREVIOUS_KEYS), so the Page is treated as unavailable.
     */
    public function safeToken(): ?string
    {
        try {
            $token = $this->access_token;
        } catch (DecryptException) {
            // The failed decrypt leaves json_last_error() set, which JsonResponse would
            // mistake for an encoding failure of the page that is being serialised.
            json_decode('[]');

            return null;
        }

        return filled($token) ? $token : null;
    }

    public function isAvailable(): bool
    {
        return $this->safeToken() !== null;
    }

    public function displayLabel(): string
    {
        return filled($this->label) ? $this->label : $this->name;
    }

    /**
     * The public shape of this Page. The link comes from Facebook and ends up as an href,
     * so only absolute http(s) URLs are passed on.
     *
     * @return array{id: int, label: string, link: ?string}
     */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->displayLabel(),
            'link' => static::safeUrl($this->link),
        ];
    }

    public static function safeUrl(?string $url): ?string
    {
        return preg_match('#^https?://[^\s/]#i', (string) $url) ? $url : null;
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereNotNull('access_token');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(Page::class);
    }

    public function recordError(string $message): void
    {
        $this->forceFill(['last_error' => mb_substr($message, 0, self::MAX_ERROR_LENGTH)])->save();
    }

    public function recordSuccess(): void
    {
        $this->forceFill(['last_fetched_at' => now(), 'last_error' => null])->save();
    }
}
