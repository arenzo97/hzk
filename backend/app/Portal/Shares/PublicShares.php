<?php

declare(strict_types=1);

namespace App\Portal\Shares;

use App\Models\PublicShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Unguessable public links for a model. At most one active (unrevoked) share per model and kind, so a read-only
 * "view" link and a "public_rota" link are made, regenerated and revoked independently.
 */
class PublicShares
{
    public const VIEW = 'view';

    public const PUBLIC_ROTA = 'public_rota';

    public const AGENDA = 'agenda';

    public function activeFor(Model $model, string $kind = self::VIEW): ?PublicShare
    {
        return PublicShare::query()
            ->where('shareable_type', $model->getMorphClass())
            ->where('shareable_id', $model->getKey())
            ->where('kind', $this->kind($kind))
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();
    }

    public function create(Model $model, User $by, string $kind = self::VIEW): PublicShare
    {
        return $this->activeFor($model, $kind) ?? PublicShare::query()->create([
            'shareable_type' => $model->getMorphClass(),
            'shareable_id' => $model->getKey(),
            'kind' => $kind,
            'token' => Str::random(64),
            'created_by' => $by->getKey(),
        ]);
    }

    public function revoke(PublicShare $share): void
    {
        if ($share->revoked_at === null) {
            $share->update(['revoked_at' => now()]);
        }
    }

    public function regenerate(Model $model, User $by, string $kind = self::VIEW): PublicShare
    {
        if ($active = $this->activeFor($model, $kind)) {
            $this->revoke($active);
        }

        return $this->create($model, $by, $kind);
    }

    /** The shared model for a live token of this kind; a token of another kind resolves to nothing. */
    public function resolve(string $token, string $kind = self::VIEW): ?Model
    {
        $share = PublicShare::query()->where('token', $token)->where('kind', $this->kind($kind))->whereNull('revoked_at')->first();

        return $share?->shareable;
    }

    private function kind(string $kind): string
    {
        if (! in_array($kind, [self::VIEW, self::PUBLIC_ROTA, self::AGENDA], true)) {
            throw new InvalidArgumentException('Unknown share kind.');
        }

        return $kind;
    }
}
