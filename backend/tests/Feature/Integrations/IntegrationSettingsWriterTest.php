<?php

namespace Tests\Feature\Integrations\IntegrationSettingsWriterTest;

use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

function writer(): IntegrationSettingsWriter
{
    return app(IntegrationSettingsWriter::class);
}

function roleWith(string $name, string $action): Role
{
    $role = Role::create(['name' => $name]);
    $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));

    return $role;
}

/** @return array<string, mixed> */
function fullSetup(array $settings = []): array
{
    return [
        'enabled' => true,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => array_replace(['tenants' => [TENANT], 'domains' => ['example.com'], 'auto_register' => false], $settings),
    ];
}

/** @return array<string, mixed>|null */
function rawRow(): ?array
{
    $row = DB::table('integrations')->where('key', 'microsoft')->first();

    return $row ? (array) $row : null;
}

/**
 * Saving $data must fail validation on $key, and nothing may be written.
 *
 * @param  array<string, mixed>  $data
 */
function expectRejected(array $data, string $key): void
{
    $before = rawRow();

    expect(fn () => writer()->save('microsoft', $data))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($key));

    expect(rawRow())->toEqual($before);
}

it('merges a partial section without touching the others', function () {
    writer()->save('microsoft', fullSetup());

    writer()->save('microsoft', ['settings' => ['domains' => ['other.org']]]);

    $integration = Integration::for('microsoft');
    expect($integration->enabled)->toBeTrue()
        ->and($integration->credentials)->toMatchArray([
            'client_id' => 'client-123',
            'client_secret' => 'super-secret',
            'secret_expires_at' => '2027-06-01',
        ])
        ->and($integration->settings['tenants'])->toBe([TENANT])
        ->and($integration->settings['domains'])->toBe(['other.org'])
        ->and($integration->settings['auto_register'])->toBeFalse();
});

it('keeps the existing secret when saved blank', function () {
    writer()->save('microsoft', fullSetup());

    writer()->save('microsoft', ['credentials' => ['client_id' => 'client-456', 'client_secret' => '']]);
    writer()->save('microsoft', ['credentials' => ['client_secret' => null]]);

    expect(Integration::for('microsoft')->credentials)
        ->client_id->toBe('client-456')
        ->client_secret->toBe('super-secret');
});

it('encrypts the secret at rest', function () {
    writer()->save('microsoft', fullSetup());

    expect(DB::table('integrations')->value('credentials'))->not->toContain('super-secret')
        ->and(Integration::for('microsoft')->credentials['client_secret'])->toBe('super-secret');
});

it('replaces unreadable stored credentials', function () {
    writer()->save('microsoft', fullSetup());
    DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

    writer()->save('microsoft', ['credentials' => ['client_id' => 'client-789', 'client_secret' => 'new-secret']]);

    $credentials = Integration::for('microsoft')->credentials;
    expect($credentials)
        ->client_id->toBe('client-789')
        ->client_secret->toBe('new-secret')
        ->and(array_filter($credentials))->not->toHaveKey('secret_expires_at');
});

it('checks the domains rule against the merged settings', function () {
    $editor = roleWith('editor', 'Update');
    writer()->save('microsoft', fullSetup(['auto_register' => true, 'default_role_id' => $editor->id]));

    expectRejected(['settings' => ['domains' => []]], 'settings.domains');
    expect(Integration::for('microsoft')->settings['domains'])->toBe(['example.com']);
});

it('checks the domains rule for a new role against the stored domains', function () {
    $editor = roleWith('editor', 'Update');
    $viewer = roleWith('viewer', 'View');
    writer()->save('microsoft', fullSetup(['domains' => [], 'auto_register' => true, 'default_role_id' => $viewer->id]));

    expectRejected(['settings' => ['default_role_id' => $editor->id]], 'settings.domains');
});

it('cannot be enabled when not set up', function () {
    writer()->save('microsoft', ['credentials' => ['client_id' => 'client-123']]);

    expectRejected(['enabled' => true], 'enabled');
    expect(Integration::for('microsoft')->enabled)->toBeFalse();
});

it('can be saved disabled without being set up', function () {
    $integration = writer()->save('microsoft', ['enabled' => false, 'credentials' => ['client_id' => 'client-123']]);

    expect($integration->exists)->toBeTrue()
        ->and(Integration::for('microsoft')->enabled)->toBeFalse();
});

describe('switching off', function () {
    it('succeeds when the stored default role is missing', function () {
        $viewer = roleWith('viewer', 'View');
        writer()->save('microsoft', fullSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
        $viewer->delete();

        writer()->save('microsoft', ['enabled' => false]);

        $integration = Integration::for('microsoft');
        expect($integration->enabled)->toBeFalse()
            ->and($integration->settings['default_role_id'])->toBe($viewer->id)
            ->and($integration->credentials['client_secret'])->toBe('super-secret');
    });

    it('succeeds when the stored settings are otherwise invalid', function () {
        $editor = roleWith('editor', 'Update');
        writer()->save('microsoft', fullSetup());
        $settings = ['tenants' => ['not-a-guid'], 'domains' => [], 'auto_register' => true, 'default_role_id' => $editor->id];
        DB::table('integrations')->where('key', 'microsoft')->update(['settings' => json_encode($settings)]);

        writer()->save('microsoft', ['enabled' => false]);

        $integration = Integration::for('microsoft');
        expect($integration->enabled)->toBeFalse()
            ->and($integration->settings)->toBe($settings);
    });

    it('succeeds with unreadable stored credentials', function () {
        writer()->save('microsoft', fullSetup());
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        writer()->save('microsoft', ['enabled' => false]);

        expect(Integration::for('microsoft')->enabled)->toBeFalse();
    });

    it('is still validated when other changes come with it', function () {
        writer()->save('microsoft', fullSetup());

        expectRejected(['enabled' => false, 'settings' => ['tenants' => ['not-a-guid']]], 'settings.tenants');
        expect(Integration::for('microsoft')->enabled)->toBeTrue();
    });
});

it('still validates the stored settings when switching on', function () {
    $viewer = roleWith('viewer', 'View');
    writer()->save('microsoft', fullSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
    writer()->save('microsoft', ['enabled' => false]);
    $viewer->delete();

    expectRejected(['enabled' => true], 'settings.default_role_id');
    expect(Integration::for('microsoft')->enabled)->toBeFalse();
});

it('rejects a tenant that is not a guid', function () {
    expectRejected(fullSetup(['tenants' => ['not-a-guid']]), 'settings.tenants');
    expect(Integration::count())->toBe(0);
});

it('rejects the consumer tenant', function () {
    writer()->save('microsoft', fullSetup());

    expectRejected(['settings' => ['tenants' => [TENANT, CONSUMER_TENANT]]], 'settings.tenants');
});

it('rejects a bad domain', function (array $domains) {
    expectRejected(fullSetup(['domains' => $domains]), 'settings.domains');
    expect(Integration::count())->toBe(0);
})->with([
    'bare @' => [['@']],
    'email address' => [['user@example.com']],
    'spaces' => [['not a domain']],
]);

it('rejects the super admin or an unknown role as the default role', function () {
    $super = Role::create(['name' => config('filament-shield.super_admin.name')]);
    writer()->save('microsoft', fullSetup());

    expectRejected(['settings' => ['default_role_id' => $super->id]], 'settings.default_role_id');
    expectRejected(['settings' => ['default_role_id' => 999999]], 'settings.default_role_id');
});

it('normalises domains', function () {
    writer()->save('microsoft', fullSetup(['domains' => ['@Example.COM', ' Other.org ', 'example.com']]));

    expect(Integration::for('microsoft')->settings['domains'])->toBe(['example.com', 'other.org']);
});

it('rejects an unknown integration key', function () {
    expect(fn () => writer()->save('nope', ['enabled' => false]))->toThrow(InvalidArgumentException::class);
});

it('exposes the expected state paths in the sign-in form groups', function () {
    $names = fn (array $components): array => array_map(fn (Component $c) => $c->getName(), $components);

    expect($names(SignInForm::connection()))
        ->toBe(['credentials.client_id', 'credentials.client_secret', 'credentials.secret_expires_at'])
        ->and($names(SignInForm::access(new MicrosoftIntegration, Integration::for('microsoft'))))
        ->toBe(['settings.tenants', 'settings.domains'])
        ->and($names(SignInForm::newUsers()))
        ->toBe(['settings.auto_register', 'settings.default_role_id']);
});
