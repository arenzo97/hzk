<?php

namespace Tests\Feature\Integrations\SignInGateTest;

use App\Integrations\SignIn\SignInDecision;
use App\Integrations\SignIn\SignInGate;
use App\Models\Integration;
use App\Models\User;
use App\Support\RoleCapabilities;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\User as OAuthUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-1111-1111-1111-111111111111';

const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

beforeEach(function () {
    Integration::for('microsoft')->fill([
        'enabled' => true,
        'credentials' => ['client_id' => 'id', 'client_secret' => 'secret'],
        'settings' => ['tenants' => [TENANT], 'domains' => ['example.org']],
    ])->save();
});

function oauthUser(array $overrides = []): OAuthUser
{
    return OAuthUser::fake(array_merge([
        'id' => 'oid-123',
        'email' => 'jane@example.org',
        'tid' => TENANT,
        'token' => 'super-secret-token',
    ], $overrides));
}

function check(OAuthUser $user, string $key = 'microsoft'): SignInDecision
{
    return app(SignInGate::class)->check($key, $user);
}

function updateSettings(array $settings): void
{
    $integration = Integration::for('microsoft');
    $integration->settings = $settings;
    $integration->save();
}

function permission(string $name): Permission
{
    return Permission::create(['name' => $name, 'guard_name' => 'web']);
}

it('allows a user from an allowed tenant and domain', function () {
    expect(check(oauthUser()))->toBe(SignInDecision::Allowed);
});

it('rejects a wrong tenant even when the email matches an existing admin', function () {
    User::factory()->create(['email' => 'admin@example.org']);

    $decision = check(oauthUser([
        'email' => 'admin@example.org',
        'tid' => '99999999-9999-9999-9999-999999999999',
    ]));

    expect($decision)->toBe(SignInDecision::IdentityRejected);
});

it('rejects a bad tid', function (mixed $tid) {
    expect(check(oauthUser(['tid' => $tid])))->toBe(SignInDecision::IdentityRejected);
})->with([
    'missing' => [null],
    'consumer tenant' => [CONSUMER_TENANT],
    'not a string' => [[TENANT]],
]);

it('rejects the consumer tenant even when it is allow-listed', function () {
    updateSettings(['tenants' => [TENANT, CONSUMER_TENANT], 'domains' => ['example.org']]);

    expect(check(oauthUser(['tid' => strtoupper(CONSUMER_TENANT)])))->toBe(SignInDecision::IdentityRejected);
});

it('rejects a wrong domain', function () {
    expect(check(oauthUser(['email' => 'jane@other.com'])))->toBe(SignInDecision::DomainRejected);
});

it('matches domains case-insensitively', function () {
    updateSettings(['tenants' => [TENANT], 'domains' => ['Example.org']]);

    expect(check(oauthUser(['email' => 'Jane@Example.ORG'])))->toBe(SignInDecision::Allowed);
});

it('refuses a disabled or unknown integration', function () {
    expect(check(oauthUser(), 'unknown'))->toBe(SignInDecision::Disabled);

    $integration = Integration::for('microsoft');
    $integration->enabled = false;
    $integration->save();

    expect(check(oauthUser()))->toBe(SignInDecision::Disabled);
});

it('logs a refusal without the token', function () {
    Log::spy();

    check(oauthUser(['tid' => null]));

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message, $context) => $message === 'sign-in refused' && ! array_key_exists('token', $context))
        ->once();
});

it('knows which roles can edit', function () {
    $editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);
    $editor->givePermissionTo(permission('Update:Page'));

    $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);
    $viewer->givePermissionTo(permission('View:Page'), permission('ViewAny:Page'));

    $creator = Role::create(['name' => 'creator', 'guard_name' => 'web']);
    $creator->givePermissionTo(permission('Create:Page'));

    $deleter = Role::create(['name' => 'deleter', 'guard_name' => 'web']);
    $deleter->givePermissionTo(permission('Delete:Page'));

    expect(RoleCapabilities::canEdit($editor))->toBeTrue()
        ->and(RoleCapabilities::canEdit($creator))->toBeTrue()
        ->and(RoleCapabilities::canEdit($deleter))->toBeTrue()
        ->and(RoleCapabilities::canEdit($viewer))->toBeFalse()
        ->and(RoleCapabilities::canEdit(null))->toBeFalse();
});
