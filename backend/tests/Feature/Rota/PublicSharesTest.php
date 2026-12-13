<?php

namespace Tests\Feature\Rota\PublicSharesTest;

use App\Models\Rota;
use App\Models\User;
use App\Portal\Shares\PublicShares;

it('creates one active share per model and returns it again', function () {
    $rota = Rota::factory()->create();
    $user = User::factory()->create();
    $shares = app(PublicShares::class);

    expect($shares->activeFor($rota))->toBeNull();

    $a = $shares->create($rota, $user);
    $b = $shares->create($rota, $user);

    expect($b->id)->toBe($a->id)->and(strlen($a->token))->toBe(64)->and($shares->activeFor($rota)->id)->toBe($a->id)
        ->and($a->created_by)->toBe($user->id);
});

it('regenerates by revoking the old share', function () {
    $rota = Rota::factory()->create();
    $user = User::factory()->create();
    $shares = app(PublicShares::class);
    $old = $shares->create($rota, $user);

    $new = $shares->regenerate($rota, $user);

    expect($new->token)->not->toBe($old->token)->and($old->fresh()->revoked_at)->not->toBeNull()
        ->and($shares->resolve($old->token))->toBeNull()
        ->and($shares->resolve($new->token)->is($rota))->toBeTrue();
});

it('resolves null for revoked shares, unknown tokens and deleted models', function () {
    $rota = Rota::factory()->create();
    $shares = app(PublicShares::class);
    $share = $shares->create($rota, User::factory()->create());

    expect($shares->resolve('nope'))->toBeNull();

    $rota->delete();
    expect($shares->resolve($share->token))->toBeNull();

    $other = Rota::factory()->create();
    $s2 = $shares->create($other, User::factory()->create());
    $shares->revoke($s2);
    expect($shares->resolve($s2->token))->toBeNull()->and($shares->activeFor($other))->toBeNull();
});
