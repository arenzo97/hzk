<?php

namespace Tests\Feature\Integrations;

use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Mail\MailConfig;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MicrosoftMailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

    private const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    private function writer(): IntegrationSettingsWriter
    {
        return app(IntegrationSettingsWriter::class);
    }

    private function microsoft(): MicrosoftIntegration
    {
        return new MicrosoftIntegration;
    }

    /** @return array<string, mixed> */
    private function fullSetup(array $settings = [], bool $enabled = true): array
    {
        return [
            'enabled' => $enabled,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => array_replace(['tenants' => [self::TENANT], 'domains' => ['example.com'], 'auto_register' => false], $settings),
        ];
    }

    /** @return array<string, mixed> */
    private function mailSetup(array $settings = [], bool $enabled = true): array
    {
        return $this->fullSetup(array_replace(['mail_from_address' => 'noreply@example.com', 'mail_enabled' => true], $settings), $enabled);
    }

    /** @return array<string, mixed>|null */
    private function rawRow(): ?array
    {
        $row = DB::table('integrations')->where('key', 'microsoft')->first();

        return $row ? (array) $row : null;
    }

    /** @param array<string, mixed> $data */
    private function assertRejected(array $data, string $key, ?string $message = null): void
    {
        $before = $this->rawRow();

        try {
            $this->writer()->save('microsoft', $data);
            $this->fail("Expected a ValidationException on {$key}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            if ($message !== null) {
                $this->assertContains($message, $e->errors()[$key]);
            }
        }

        $this->assertEquals($before, $this->rawRow(), 'Nothing may be written when validation fails.');
    }

    public function test_mail_is_not_set_up_without_a_sender(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertFalse($this->microsoft()->mailIsSetUp(Integration::for('microsoft')));
    }

    public function test_mail_tenant_defaults_to_the_only_sign_in_tenant(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup(['mail_from_address' => 'noreply@example.com']));

        $integration = Integration::for('microsoft');
        $this->assertSame(self::TENANT, $this->microsoft()->mailTenant($integration));
        $this->assertTrue($this->microsoft()->mailIsSetUp($integration));
    }

    public function test_explicit_mail_tenant_wins(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup(['mail_from_address' => 'noreply@example.com', 'mail_tenant' => self::OTHER_TENANT]));

        $this->assertSame(self::OTHER_TENANT, $this->microsoft()->mailTenant(Integration::for('microsoft')));
    }

    public function test_multiple_tenants_need_an_explicit_mail_tenant(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup(['tenants' => [self::TENANT, self::OTHER_TENANT], 'mail_from_address' => 'noreply@example.com']));

        $integration = Integration::for('microsoft');
        $this->assertNull($this->microsoft()->mailTenant($integration));
        $this->assertFalse($this->microsoft()->mailIsSetUp($integration));
        $this->assertRejected(['settings' => ['mail_enabled' => true]], 'settings.mail_enabled');
    }

    public function test_mail_settings_are_validated(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertRejected(['settings' => ['mail_from_address' => 'not-an-email']], 'settings.mail_from_address', 'Enter a valid email address.');
        $this->assertRejected(['settings' => ['mail_tenant' => 'abc']], 'settings.mail_tenant', 'The tenant ID must be a GUID.');
        $this->assertRejected(['settings' => ['mail_tenant' => self::CONSUMER_TENANT]], 'settings.mail_tenant', 'The personal Microsoft account tenant is not allowed.');
        $this->assertRejected(['settings' => ['mail_from_name' => str_repeat('a', 101)]], 'settings.mail_from_name', 'The sender name may be at most 100 characters.');
    }

    public function test_sender_is_trimmed_on_save(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->writer()->save('microsoft', ['settings' => ['mail_from_address' => ' noreply@example.com ', 'mail_from_name' => ' Website ']]);

        $settings = Integration::for('microsoft')->settings;
        $this->assertSame('noreply@example.com', $settings['mail_from_address']);
        $this->assertSame('Website', $settings['mail_from_name']);
    }

    public function test_mail_cannot_be_turned_on_until_set_up(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertRejected(['settings' => ['mail_enabled' => true]], 'settings.mail_enabled', 'Finish setting up email before turning it on.');
    }

    public function test_mail_kill_switch_writes_only_mail_enabled(): void
    {
        $viewer = Role::create(['name' => 'viewer']);
        $viewer->givePermissionTo(Permission::create(['name' => 'View:Page']));
        $this->writer()->save('microsoft', $this->mailSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
        $viewer->delete();
        $before = Integration::for('microsoft');

        $this->writer()->save('microsoft', ['settings' => ['mail_enabled' => false]]);

        $after = Integration::for('microsoft');
        $this->assertFalse($after->settings['mail_enabled']);
        $this->assertEquals(array_replace($before->settings, ['mail_enabled' => false]), $after->settings);
        $this->assertTrue($after->enabled);
        $this->assertSame($before->safeCredentials(), $after->safeCredentials());
    }

    public function test_saving_mail_settings_leaves_sign_in_alone(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup(enabled: false));

        $this->writer()->save('microsoft', ['settings' => ['mail_from_address' => 'noreply@example.com', 'mail_enabled' => true]]);

        $this->assertFalse(Integration::for('microsoft')->enabled);
    }

    public function test_sign_in_switch_leaves_mail_settings_alone(): void
    {
        $this->writer()->save('microsoft', $this->mailSetup(['mail_from_name' => 'Website']));

        $this->writer()->save('microsoft', ['enabled' => false]);
        $this->writer()->save('microsoft', ['settings' => ['domains' => ['other.org']]]);

        $settings = Integration::for('microsoft')->settings;
        $this->assertTrue($settings['mail_enabled']);
        $this->assertSame('noreply@example.com', $settings['mail_from_address']);
        $this->assertSame('Website', $settings['mail_from_name']);
    }

    public function test_mail_usable_ignores_sign_in_switch(): void
    {
        $this->writer()->save('microsoft', $this->mailSetup(['mail_from_name' => 'Website'], enabled: false));

        $config = app(IntegrationRegistry::class)->usableMailConfig();

        $this->assertInstanceOf(MailConfig::class, $config);
        $this->assertSame('microsoft', $config->integrationKey);
        $this->assertSame(self::TENANT, $config->tenantId);
        $this->assertSame('client-123', $config->clientId);
        $this->assertSame('super-secret', $config->clientSecret);
        $this->assertSame('noreply@example.com', $config->fromAddress);
        $this->assertSame('Website', $config->fromName);
    }

    public function test_mail_off_is_not_usable(): void
    {
        $this->writer()->save('microsoft', $this->mailSetup(['mail_enabled' => false]));

        $this->assertNull(app(IntegrationRegistry::class)->usableMailConfig());
    }

    public function test_unreadable_credentials_make_mail_unusable(): void
    {
        $this->writer()->save('microsoft', $this->mailSetup());
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        $this->assertNull(app(IntegrationRegistry::class)->usableMailConfig());
    }

    public function test_from_name_falls_back_to_site_name_then_app_name(): void
    {
        config(['app.name' => 'App Name']);
        $this->writer()->save('microsoft', $this->mailSetup());
        $registry = app(IntegrationRegistry::class);

        $this->assertSame('App Name', $registry->usableMailConfig()->fromName);

        SiteSetting::current()->update(['site_name' => 'Site Name']);

        $this->assertSame('Site Name', $registry->usableMailConfig()->fromName);
    }

    public function test_config_ignoring_switch(): void
    {
        $this->writer()->save('microsoft', $this->mailSetup(['mail_enabled' => false]));
        $integration = Integration::for('microsoft');

        $this->assertNull($this->microsoft()->mailConfig($integration));
        $this->assertInstanceOf(MailConfig::class, $this->microsoft()->mailConfig($integration, ignoreSwitch: true));
    }

    public function test_fingerprint_changes_with_credentials(): void
    {
        $a = new MailConfig('microsoft', self::TENANT, 'client', 'secret-a', 'noreply@example.com', 'Site');
        $b = new MailConfig('microsoft', self::TENANT, 'client', 'secret-b', 'noreply@example.com', 'Site');
        $c = new MailConfig('microsoft', self::TENANT, 'client', 'secret-a', 'noreply@example.com', 'Site');

        $this->assertNotSame($a->fingerprint(), $b->fingerprint());
        $this->assertSame($a->fingerprint(), $c->fingerprint());
    }

    public function test_registry_lists_microsoft_as_a_mail_integration(): void
    {
        $registry = app(IntegrationRegistry::class);

        $this->assertSame(['microsoft'], array_keys($registry->mail()));
        $this->assertInstanceOf(MicrosoftIntegration::class, $registry->mailFor('microsoft'));
        $this->assertNull($registry->mailFor('unknown'));
    }
}
