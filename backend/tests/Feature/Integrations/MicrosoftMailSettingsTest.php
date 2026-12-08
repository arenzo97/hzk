<?php

namespace Tests\Feature\Integrations\MicrosoftMailSettingsTest;

use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Mail\MailConfig;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

function writer(): IntegrationSettingsWriter
{
    return app(IntegrationSettingsWriter::class);
}

function microsoft(): MicrosoftIntegration
{
    return new MicrosoftIntegration;
}

/** @return array<string, mixed> */
function fullSetup(array $settings = [], bool $enabled = true): array
{
    return [
        'enabled' => $enabled,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => array_replace(['tenants' => [TENANT], 'domains' => ['example.com'], 'auto_register' => false], $settings),
    ];
}

/** @return array<string, mixed> */
function mailSetup(array $settings = [], bool $enabled = true): array
{
    return fullSetup(array_replace(['mail_from_address' => 'noreply@example.com', 'mail_enabled' => true], $settings), $enabled);
}

/** @return array<string, mixed>|null */
function rawRow(): ?array
{
    $row = DB::table('integrations')->where('key', 'microsoft')->first();

    return $row ? (array) $row : null;
}

/**
 * Saving $data must fail validation on $key (with $message, if given), and nothing may be written.
 *
 * @param  array<string, mixed>  $data
 */
function expectRejected(array $data, string $key, ?string $message = null): void
{
    $before = rawRow();

    expect(fn () => writer()->save('microsoft', $data))
        ->toThrow(function (ValidationException $e) use ($key, $message) {
            expect($e->errors())->toHaveKey($key);

            if ($message !== null) {
                expect($e->errors()[$key])->toContain($message);
            }
        });

    expect(rawRow())->toEqual($before);
}

it('is not set up for mail without a sender', function () {
    writer()->save('microsoft', fullSetup());

    expect(microsoft()->mailIsSetUp(Integration::for('microsoft')))->toBeFalse();
});

it('defaults the mail tenant to the only sign-in tenant', function () {
    writer()->save('microsoft', fullSetup(['mail_from_address' => 'noreply@example.com']));

    $integration = Integration::for('microsoft');
    expect(microsoft()->mailTenant($integration))->toBe(TENANT)
        ->and(microsoft()->mailIsSetUp($integration))->toBeTrue();
});

it('prefers an explicit mail tenant', function () {
    writer()->save('microsoft', fullSetup(['mail_from_address' => 'noreply@example.com', 'mail_tenant' => OTHER_TENANT]));

    expect(microsoft()->mailTenant(Integration::for('microsoft')))->toBe(OTHER_TENANT);
});

it('needs an explicit mail tenant when there are several tenants', function () {
    writer()->save('microsoft', fullSetup(['tenants' => [TENANT, OTHER_TENANT], 'mail_from_address' => 'noreply@example.com']));

    $integration = Integration::for('microsoft');
    expect(microsoft()->mailTenant($integration))->toBeNull()
        ->and(microsoft()->mailIsSetUp($integration))->toBeFalse();
    expectRejected(['settings' => ['mail_enabled' => true]], 'settings.mail_enabled');
});

it('validates the mail settings', function (array $settings, string $key, string $message) {
    writer()->save('microsoft', fullSetup());

    expectRejected(['settings' => $settings], $key, $message);
})->with([
    'bad sender' => [['mail_from_address' => 'not-an-email'], 'settings.mail_from_address', 'Enter a valid email address.'],
    'bad tenant' => [['mail_tenant' => 'abc'], 'settings.mail_tenant', 'The tenant ID must be a GUID.'],
    'consumer tenant' => [['mail_tenant' => CONSUMER_TENANT], 'settings.mail_tenant', 'The personal Microsoft account tenant is not allowed.'],
    'long sender name' => [['mail_from_name' => str_repeat('a', 101)], 'settings.mail_from_name', 'The sender name may be at most 100 characters.'],
]);

it('trims the sender on save', function () {
    writer()->save('microsoft', fullSetup());

    writer()->save('microsoft', ['settings' => ['mail_from_address' => ' noreply@example.com ', 'mail_from_name' => ' Website ']]);

    expect(Integration::for('microsoft')->settings)
        ->mail_from_address->toBe('noreply@example.com')
        ->mail_from_name->toBe('Website');
});

it('cannot turn mail on until it is set up', function () {
    writer()->save('microsoft', fullSetup());

    expectRejected(['settings' => ['mail_enabled' => true]], 'settings.mail_enabled', 'Finish setting up email before turning it on.');
});

it('writes only mail_enabled from the mail kill switch', function () {
    $viewer = Role::create(['name' => 'viewer']);
    $viewer->givePermissionTo(Permission::create(['name' => 'View:Page']));
    writer()->save('microsoft', mailSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
    $viewer->delete();
    $before = Integration::for('microsoft');

    writer()->save('microsoft', ['settings' => ['mail_enabled' => false]]);

    $after = Integration::for('microsoft');
    expect($after->settings['mail_enabled'])->toBeFalse()
        ->and($after->settings)->toEqual(array_replace($before->settings, ['mail_enabled' => false]))
        ->and($after->enabled)->toBeTrue()
        ->and($after->safeCredentials())->toBe($before->safeCredentials());
});

it('leaves sign-in alone when saving mail settings', function () {
    writer()->save('microsoft', fullSetup(enabled: false));

    writer()->save('microsoft', ['settings' => ['mail_from_address' => 'noreply@example.com', 'mail_enabled' => true]]);

    expect(Integration::for('microsoft')->enabled)->toBeFalse();
});

it('leaves mail settings alone when switching sign-in', function () {
    writer()->save('microsoft', mailSetup(['mail_from_name' => 'Website']));

    writer()->save('microsoft', ['enabled' => false]);
    writer()->save('microsoft', ['settings' => ['domains' => ['other.org']]]);

    expect(Integration::for('microsoft')->settings)
        ->mail_enabled->toBeTrue()
        ->mail_from_address->toBe('noreply@example.com')
        ->mail_from_name->toBe('Website');
});

it('ignores the sign-in switch when deciding mail is usable', function () {
    writer()->save('microsoft', mailSetup(['mail_from_name' => 'Website'], enabled: false));

    $config = app(IntegrationRegistry::class)->usableMailConfig();

    expect($config)->toBeInstanceOf(MailConfig::class)
        ->integrationKey->toBe('microsoft')
        ->tenantId->toBe(TENANT)
        ->clientId->toBe('client-123')
        ->clientSecret->toBe('super-secret')
        ->fromAddress->toBe('noreply@example.com')
        ->fromName->toBe('Website');
});

it('is not usable for mail when mail is off', function () {
    writer()->save('microsoft', mailSetup(['mail_enabled' => false]));

    expect(app(IntegrationRegistry::class)->usableMailConfig())->toBeNull();
});

it('is not usable for mail with unreadable credentials', function () {
    writer()->save('microsoft', mailSetup());
    DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

    expect(app(IntegrationRegistry::class)->usableMailConfig())->toBeNull();
});

it('falls back to the site name and then the app name for the sender name', function () {
    config(['app.name' => 'App Name']);
    writer()->save('microsoft', mailSetup());
    $registry = app(IntegrationRegistry::class);

    expect($registry->usableMailConfig()->fromName)->toBe('App Name');

    SiteSetting::current()->update(['site_name' => 'Site Name']);

    expect($registry->usableMailConfig()->fromName)->toBe('Site Name');
});

it('can build the mail config ignoring the switch', function () {
    writer()->save('microsoft', mailSetup(['mail_enabled' => false]));
    $integration = Integration::for('microsoft');

    expect(microsoft()->mailConfig($integration))->toBeNull()
        ->and(microsoft()->mailConfig($integration, ignoreSwitch: true))->toBeInstanceOf(MailConfig::class);
});

it('changes the fingerprint with the credentials', function () {
    $a = new MailConfig('microsoft', TENANT, 'client', 'secret-a', 'noreply@example.com', 'Site');
    $b = new MailConfig('microsoft', TENANT, 'client', 'secret-b', 'noreply@example.com', 'Site');
    $c = new MailConfig('microsoft', TENANT, 'client', 'secret-a', 'noreply@example.com', 'Site');

    expect($a->fingerprint())->not->toBe($b->fingerprint())
        ->toBe($c->fingerprint());
});

it('lists microsoft as a mail integration in the registry', function () {
    $registry = app(IntegrationRegistry::class);

    expect(array_keys($registry->mail()))->toBe(['microsoft'])
        ->and($registry->mailFor('microsoft'))->toBeInstanceOf(MicrosoftIntegration::class)
        ->and($registry->mailFor('unknown'))->toBeNull();
});
