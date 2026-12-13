<?php

declare(strict_types=1);

namespace App\Portal\Shares;

use App\Models\PublicShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Unguessable public links for a model. At most one active (unrevoked) share per model. */
class PublicShares
{
    public function activeFor(Model $model): ?PublicShare
    {
        return PublicShare::query()
            ->where('shareable_type', $model->getMorphClass())
            ->where('shareable_id', $model->getKey())
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();
    }

    public function create(Model $model, User $by): PublicShare
    {
        return $this->activeFor($model) ?? PublicShare::query()->create([
            'shareable_type' => $model->getMorphClass(),
            'shareable_id' => $model->getKey(),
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

    public function regenerate(Model $model, User $by): PublicShare
    {
        if ($active = $this->activeFor($model)) {
            $this->revoke($active);
        }

        return $this->create($model, $by);
    }

    public function resolve(string $token): ?Model
    {
        $share = PublicShare::query()->where('token', $token)->whereNull('revoked_at')->first();

        return $share?->shareable;
    }
}
