<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\Integrations;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationsPageTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    private function actAsSuperAdmin(): Role
    {
        $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        return $role;
    }

    private function roleWith(string $name, string $action): Role
    {
        $role = Role::create(['name' => $name]);
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));

        return $role;
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        $base = [
            'enabled' => true,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret'],
            'settings' => ['tenants' => [self::TENANT], 'domains' => [], 'auto_register' => false],
        ];

        foreach ($overrides as $group => $value) {
            $base[$group] = is_array($value) ? array_replace($base[$group], $value) : $value;
        }

        return ['microsoft' => $base];
    }

    public function test_non_super_admin_gets_403(): void
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        $this->get(Integrations::getUrl())->assertForbidden();
    }

    public function test_saves_settings_and_encrypts_secret(): void
    {
        $this->actAsSuperAdmin();

        Livewire::test(Integrations::class)
            ->fillForm($this->payload(['settings' => ['domains' => ['@Example.COM']]]))
            ->call('save')
            ->assertHasNoFormErrors();

        $integration = Integration::for('microsoft');
        $this->assertTrue($integration->enabled);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
        $this->assertSame([self::TENANT], $integration->settings['tenants']);
        $this->assertSame(['example.com'], $integration->settings['domains']);
        $this->assertStringNotContainsString('super-secret', DB::table('integrations')->value('credentials'));
    }

    public function test_blank_secret_keeps_existing_secret(): void
    {
        $this->actAsSuperAdmin();
        $page = Livewire::test(Integrations::class)->fillForm($this->payload())->call('save');

        $page->fillForm($this->payload([
            'credentials' => ['client_id' => 'client-456', 'client_secret' => ''],
        ]))->call('save')->assertHasNoFormErrors();

        $credentials = Integration::for('microsoft')->credentials;
        $this->assertSame('client-456', $credentials['client_id']);
        $this->assertSame('super-secret', $credentials['client_secret']);
    }

    public function test_secret_is_never_rendered_back_into_the_form(): void
    {
        $this->actAsSuperAdmin();
        Livewire::test(Integrations::class)->fillForm($this->payload())->call('save');

        Livewire::test(Integrations::class)
            ->assertDontSee('super-secret')
            ->assertSet('data.microsoft.credentials.client_secret', null);
    }

    public function test_domains_required_when_default_role_can_edit(): void
    {
        $this->actAsSuperAdmin();
        $editor = $this->roleWith('editor', 'Update');
        $viewer = $this->roleWith('viewer', 'View');
        $auto = ['settings' => ['auto_register' => true, 'default_role_id' => $editor->id]];

        Livewire::test(Integrations::class)
            ->fillForm($this->payload($auto))
            ->call('save')
            ->assertHasFormErrors(['microsoft.settings.domains' => 'required']);

        Livewire::test(Integrations::class)
            ->fillForm($this->payload(['settings' => ['auto_register' => true, 'default_role_id' => $viewer->id]]))
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_default_role_required_when_auto_register_is_on(): void
    {
        $this->actAsSuperAdmin();

        Livewire::test(Integrations::class)
            ->fillForm($this->payload(['settings' => ['auto_register' => true]]))
            ->call('save')
            ->assertHasFormErrors(['microsoft.settings.default_role_id' => 'required']);
    }

    public function test_rejects_non_guid_tenant(): void
    {
        $this->actAsSuperAdmin();

        Livewire::test(Integrations::class)
            ->fillForm($this->payload(['settings' => ['tenants' => ['not-a-guid']]]))
            ->call('save')
            ->assertHasFormErrors(['microsoft.settings.tenants.0']);
    }

    public function test_super_admin_role_not_offered_as_default(): void
    {
        $super = $this->actAsSuperAdmin();
        $viewer = $this->roleWith('viewer', 'View');

        $page = Livewire::test(Integrations::class);
        $options = $page->instance()->getSchema('form')
            ->getFlatFields(withHidden: true)['microsoft.settings.default_role_id']->getOptions();
        $this->assertSame([$viewer->id => 'viewer'], $options);

        $page->fillForm($this->payload(['settings' => ['auto_register' => true, 'default_role_id' => $super->id]]))
            ->call('save')
            ->assertHasFormErrors(['microsoft.settings.default_role_id']);
    }

    public function test_enabled_requires_client_id_secret_and_tenant(): void
    {
        $this->actAsSuperAdmin();

        Livewire::test(Integrations::class)
            ->fillForm($this->payload([
                'credentials' => ['client_id' => '', 'client_secret' => ''],
                'settings' => ['tenants' => []],
            ]))
            ->call('save')
            ->assertHasFormErrors([
                'microsoft.credentials.client_id' => 'required',
                'microsoft.credentials.client_secret' => 'required',
                'microsoft.settings.tenants' => 'required',
            ]);
    }

    public function test_disabled_integration_saves_without_credentials(): void
    {
        $this->actAsSuperAdmin();

        Livewire::test(Integrations::class)
            ->fillForm($this->payload(['enabled' => false, 'credentials' => ['client_id' => '', 'client_secret' => ''], 'settings' => ['tenants' => []]]))
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_domains_reject_entries_that_are_not_domains(): void
    {
        $this->actAsSuperAdmin();
        $editor = $this->roleWith('editor', 'Update');

        foreach ([['@'], ['user@example.com']] as $domains) {
            Livewire::test(Integrations::class)
                ->fillForm($this->payload(['settings' => [
                    'auto_register' => true,
                    'default_role_id' => $editor->id,
                    'domains' => $domains,
                ]]))
                ->call('save')
                ->assertHasFormErrors(['microsoft.settings.domains.0']);
        }

        $this->assertSame(0, Integration::count());
    }

    public function test_unreadable_credentials_page_loads_and_secret_can_be_reentered(): void
    {
        $this->actAsSuperAdmin();
        Livewire::test(Integrations::class)->fillForm($this->payload())->call('save');
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        $this->get(Integrations::getUrl())->assertOk()->assertSee('Not set.');

        Livewire::test(Integrations::class)
            ->assertSet('data.microsoft.credentials.client_id', null)
            ->fillForm($this->payload(['credentials' => ['client_id' => 'client-789', 'client_secret' => 'new-secret']]))
            ->call('save')
            ->assertHasNoFormErrors();

        $credentials = Integration::for('microsoft')->credentials;
        $this->assertSame('client-789', $credentials['client_id']);
        $this->assertSame('new-secret', $credentials['client_secret']);
    }
}
