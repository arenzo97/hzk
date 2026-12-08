<?php

namespace Tests\Feature\Integrations\IntegrationModelTest;

use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Two\User as OAuthUser;

it('returns an unsaved, disabled integration when one is missing', function () {
    $integration = Integration::for('microsoft');

    expect($integration->exists)->toBeFalse()
        ->and($integration->enabled)->toBeFalse()
        ->and($integration->settings)->toBe([])
        ->and($integration->credentials)->toBe([])
        ->and(Integration::count())->toBe(0);
});

it('encrypts credentials at rest', function () {
    $integration = Integration::for('microsoft');
    $integration->credentials = ['client_secret' => 's3cret'];
    $integration->save();

    $raw = DB::table('integrations')->value('credentials');

    expect($raw)->not->toContain('s3cret')
        ->and(Integration::for('microsoft')->credentials)->toBe(['client_secret' => 's3cret']);
});

it('keys a socialite user by tenant and object id', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $link = SocialiteUser::createForProvider(
        'microsoft',
        OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']),
        $user,
    );

    expect(SocialiteUser::findForProvider('microsoft', OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-b'])))->toBeNull();

    $found = SocialiteUser::findForProvider('microsoft', OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']));
    expect($found->is($link))->toBeTrue()
        ->and($found->getUser()->is($user))->toBeTrue();

    expect(fn () => SocialiteUser::createForProvider(
        'microsoft',
        OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']),
        $other,
    ))->toThrow(QueryException::class);
});

it('stops a user without a password from logging in with one', function () {
    $user = User::factory()->create(['password' => null]);

    expect($user->hasPassword())->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => '']))->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => 'password']))->toBeFalse();
});

it('returns safe credentials even when the payload is unreadable', function () {
    $integration = Integration::for('microsoft');
    $integration->fill(['enabled' => true, 'credentials' => ['client_secret' => 's3cret']])->save();

    expect(Integration::for('microsoft')->safeCredentials())->toBe(['client_secret' => 's3cret'])
        ->and(Integration::for('other')->safeCredentials())->toBe([]);

    DB::table('integrations')->update(['credentials' => 'not-decryptable']);

    expect(Integration::for('microsoft')->safeCredentials())->toBe([]);
});
