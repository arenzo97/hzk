<?php

namespace Tests\Feature\Integrations;

use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use Filament\Schemas\Components\Component;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationSettingsWriterTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    private function writer(): IntegrationSettingsWriter
    {
        return app(IntegrationSettingsWriter::class);
    }

    private function roleWith(string $name, string $action): Role
    {
        $role = Role::create(['name' => $name]);
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));

        return $role;
    }

    /** @return array<string, mixed> */
    private function fullSetup(array $settings = []): array
    {
        return [
            'enabled' => true,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => array_replace(['tenants' => [self::TENANT], 'domains' => ['example.com'], 'auto_register' => false], $settings),
        ];
    }

    /** @return array<string, mixed>|null */
    private function rawRow(): ?array
    {
        $row = DB::table('integrations')->where('key', 'microsoft')->first();

        return $row ? (array) $row : null;
    }

    /** @param array<string, mixed> $data */
    private function assertRejected(array $data, string $key): void
    {
        $before = $this->rawRow();

        try {
            $this->writer()->save('microsoft', $data);
            $this->fail("Expected a ValidationException on {$key}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }

        $this->assertEquals($before, $this->rawRow(), 'Nothing may be written when validation fails.');
    }

    public function test_merges_partial_section_without_touching_others(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->writer()->save('microsoft', ['settings' => ['domains' => ['other.org']]]);

        $integration = Integration::for('microsoft');
        $this->assertTrue($integration->enabled);
        $this->assertSame('client-123', $integration->credentials['client_id']);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
        $this->assertSame('2027-06-01', $integration->credentials['secret_expires_at']);
        $this->assertSame([self::TENANT], $integration->settings['tenants']);
        $this->assertSame(['other.org'], $integration->settings['domains']);
        $this->assertFalse($integration->settings['auto_register']);
    }

    public function test_blank_secret_keeps_existing_secret(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->writer()->save('microsoft', ['credentials' => ['client_id' => 'client-456', 'client_secret' => '']]);
        $this->writer()->save('microsoft', ['credentials' => ['client_secret' => null]]);

        $credentials = Integration::for('microsoft')->credentials;
        $this->assertSame('client-456', $credentials['client_id']);
        $this->assertSame('super-secret', $credentials['client_secret']);
    }

    public function test_secret_encrypted_at_rest(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertStringNotContainsString('super-secret', DB::table('integrations')->value('credentials'));
        $this->assertSame('super-secret', Integration::for('microsoft')->credentials['client_secret']);
    }

    public function test_unreadable_stored_credentials_are_replaced(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        $this->writer()->save('microsoft', ['credentials' => ['client_id' => 'client-789', 'client_secret' => 'new-secret']]);

        $credentials = Integration::for('microsoft')->credentials;
        $this->assertSame('client-789', $credentials['client_id']);
        $this->assertSame('new-secret', $credentials['client_secret']);
        $this->assertArrayNotHasKey('secret_expires_at', array_filter($credentials));
    }

    public function test_domains_rule_checked_against_merged_settings(): void
    {
        $editor = $this->roleWith('editor', 'Update');
        $this->writer()->save('microsoft', $this->fullSetup(['auto_register' => true, 'default_role_id' => $editor->id]));

        $this->assertRejected(['settings' => ['domains' => []]], 'settings.domains');
        $this->assertSame(['example.com'], Integration::for('microsoft')->settings['domains']);
    }

    public function test_domains_rule_uses_new_role_against_stored_domains(): void
    {
        $editor = $this->roleWith('editor', 'Update');
        $viewer = $this->roleWith('viewer', 'View');
        $this->writer()->save('microsoft', $this->fullSetup(['domains' => [], 'auto_register' => true, 'default_role_id' => $viewer->id]));

        $this->assertRejected(['settings' => ['default_role_id' => $editor->id]], 'settings.domains');
    }

    public function test_cannot_enable_when_not_set_up(): void
    {
        $this->writer()->save('microsoft', ['credentials' => ['client_id' => 'client-123']]);

        $this->assertRejected(['enabled' => true], 'enabled');
        $this->assertFalse(Integration::for('microsoft')->enabled);
    }

    public function test_can_save_disabled_without_being_set_up(): void
    {
        $integration = $this->writer()->save('microsoft', ['enabled' => false, 'credentials' => ['client_id' => 'client-123']]);

        $this->assertTrue($integration->exists);
        $this->assertFalse(Integration::for('microsoft')->enabled);
    }

    public function test_switching_off_succeeds_when_stored_default_role_is_missing(): void
    {
        $viewer = $this->roleWith('viewer', 'View');
        $this->writer()->save('microsoft', $this->fullSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
        $viewer->delete();

        $this->writer()->save('microsoft', ['enabled' => false]);

        $integration = Integration::for('microsoft');
        $this->assertFalse($integration->enabled);
        $this->assertSame($viewer->id, $integration->settings['default_role_id']);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
    }

    public function test_switching_off_succeeds_when_stored_settings_are_otherwise_invalid(): void
    {
        $editor = $this->roleWith('editor', 'Update');
        $this->writer()->save('microsoft', $this->fullSetup());
        $settings = ['tenants' => ['not-a-guid'], 'domains' => [], 'auto_register' => true, 'default_role_id' => $editor->id];
        DB::table('integrations')->where('key', 'microsoft')->update(['settings' => json_encode($settings)]);

        $this->writer()->save('microsoft', ['enabled' => false]);

        $integration = Integration::for('microsoft');
        $this->assertFalse($integration->enabled);
        $this->assertSame($settings, $integration->settings);
    }

    public function test_switching_off_succeeds_with_unreadable_stored_credentials(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        $this->writer()->save('microsoft', ['enabled' => false]);

        $this->assertFalse(Integration::for('microsoft')->enabled);
    }

    public function test_switching_on_still_validates_stored_settings(): void
    {
        $viewer = $this->roleWith('viewer', 'View');
        $this->writer()->save('microsoft', $this->fullSetup(['auto_register' => true, 'default_role_id' => $viewer->id]));
        $this->writer()->save('microsoft', ['enabled' => false]);
        $viewer->delete();

        $this->assertRejected(['enabled' => true], 'settings.default_role_id');
        $this->assertFalse(Integration::for('microsoft')->enabled);
    }

    public function test_switching_off_with_other_changes_is_still_validated(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertRejected(['enabled' => false, 'settings' => ['tenants' => ['not-a-guid']]], 'settings.tenants');
        $this->assertTrue(Integration::for('microsoft')->enabled);
    }

    public function test_rejects_non_guid_tenant(): void
    {
        $this->assertRejected($this->fullSetup(['tenants' => ['not-a-guid']]), 'settings.tenants');
        $this->assertSame(0, Integration::count());
    }

    public function test_rejects_consumer_tenant(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertRejected(['settings' => ['tenants' => [self::TENANT, self::CONSUMER_TENANT]]], 'settings.tenants');
    }

    public function test_rejects_bad_domain(): void
    {
        foreach ([['@'], ['user@example.com'], ['not a domain']] as $domains) {
            $this->assertRejected($this->fullSetup(['domains' => $domains]), 'settings.domains');
        }

        $this->assertSame(0, Integration::count());
    }

    public function test_rejects_super_admin_and_unknown_default_role(): void
    {
        $super = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $this->writer()->save('microsoft', $this->fullSetup());

        $this->assertRejected(['settings' => ['default_role_id' => $super->id]], 'settings.default_role_id');
        $this->assertRejected(['settings' => ['default_role_id' => 999999]], 'settings.default_role_id');
    }

    public function test_normalises_domains(): void
    {
        $this->writer()->save('microsoft', $this->fullSetup(['domains' => ['@Example.COM', ' Other.org ', 'example.com']]));

        $this->assertSame(['example.com', 'other.org'], Integration::for('microsoft')->settings['domains']);
    }

    public function test_unknown_key_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->writer()->save('nope', ['enabled' => false]);
    }

    public function test_sign_in_form_groups_expose_expected_state_paths(): void
    {
        $names = fn (array $components): array => array_map(fn (Component $c) => $c->getName(), $components);

        $this->assertSame(
            ['credentials.client_id', 'credentials.client_secret', 'credentials.secret_expires_at'],
            $names(SignInForm::connection()),
        );
        $this->assertSame(
            ['settings.tenants', 'settings.domains'],
            $names(SignInForm::access(new MicrosoftIntegration, Integration::for('microsoft'))),
        );
        $this->assertSame(
            ['settings.auto_register', 'settings.default_role_id'],
            $names(SignInForm::newUsers()),
        );
    }
}
