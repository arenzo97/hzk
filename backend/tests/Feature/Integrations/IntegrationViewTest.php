<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\IntegrationSetup;
use App\Filament\Pages\IntegrationView;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationViewTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    private function actAsSuperAdmin(): User
    {
        $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function editingRole(): Role
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'Create:Page']));

        return $role;
    }

    private function viewerRole(): Role
    {
        return Role::create(['name' => 'viewer']);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function storeSetUpMicrosoft(bool $enabled = true, array $settings = []): void
    {
        Integration::for('microsoft')->fill([
            'enabled' => $enabled,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => $settings + ['tenants' => [self::TENANT], 'domains' => ['example.com'], 'auto_register' => false],
        ])->save();
    }

    private function page(): Testable
    {
        return Livewire::test(IntegrationView::class, ['integration' => 'microsoft']);
    }

    private function edit(string $section): TestAction
    {
        return TestAction::make('edit')->schemaComponent($section, 'content');
    }

    /** @return array<string, mixed> */
    private function storedRow(): array
    {
        $integration = Integration::for('microsoft');

        return [
            'enabled' => $integration->enabled,
            'credentials' => $integration->credentials,
            'settings' => $integration->settings,
        ];
    }

    public function test_non_super_admin_gets_403(): void
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
        $this->storeSetUpMicrosoft();

        $this->get('/integrations/microsoft')->assertForbidden();
    }

    public function test_unknown_integration_404(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations/nope')->assertNotFound();
    }

    public function test_route_name_and_url(): void
    {
        $this->assertSame(url('/integrations/microsoft'), IntegrationView::getUrl(['integration' => 'microsoft']));
        $this->assertSame(url('/integrations/microsoft'), route('filament.admin.pages.integrations.view', ['integration' => 'microsoft']));
        $this->assertFalse(IntegrationView::shouldRegisterNavigation());
    }

    public function test_not_set_up_redirects_to_setup(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations/microsoft')->assertRedirect(IntegrationSetup::getUrl(['integration' => 'microsoft']));
    }

    public function test_integration_key_cannot_be_changed_from_the_browser(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->page()->set('integration', 'other');
    }

    public function test_shows_sections_without_secret_value(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft(settings: [
            'tenants' => [self::TENANT, self::OTHER_TENANT],
            'auto_register' => true,
            'default_role_id' => $this->viewerRole()->id,
        ]);

        $this->get('/integrations/microsoft')
            ->assertOk()
            ->assertSee('/images/integrations/microsoft.svg')
            ->assertSee('Microsoft 365')
            ->assertSeeInOrder(['Connection', 'Who can sign in', 'New users', 'Redirect URIs', 'Linked users'])
            ->assertSee('client-123')
            ->assertSee('Set (expires 2027-06-01)')
            ->assertSee('example.com')
            ->assertSee('viewer')
            ->assertSee(route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft']))
            ->assertSee(route('filament.admin.integrations.link.callback', ['provider' => 'microsoft']))
            ->assertSee('Turn off sign-in')
            ->assertDontSee('Turn on sign-in')
            ->assertSee('Run setup again')
            ->assertDontSee('super-secret');

        $this->page()
            ->assertSee('2 tenants')
            ->assertDontSee('super-secret')
            ->mountAction($this->edit('connection'))
            ->assertActionMounted($this->edit('connection'))
            ->assertSchemaStateSet([
                'credentials.client_id' => 'client-123',
                'credentials.client_secret' => null,
                'credentials.secret_expires_at' => '2027-06-01',
            ])
            ->assertDontSee('super-secret');
    }

    public function test_edit_connection_blank_secret_keeps_it(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $this->page()
            ->callAction($this->edit('connection'), data: [
                'credentials.client_id' => 'client-456',
                'credentials.client_secret' => null,
                'credentials.secret_expires_at' => '2028-01-31',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $integration = Integration::for('microsoft');
        $this->assertSame('client-456', $integration->credentials['client_id']);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
        $this->assertSame('2028-01-31', $integration->credentials['secret_expires_at']);
        $this->assertSame([self::TENANT], $integration->settings['tenants']);
        $this->assertTrue($integration->enabled);
    }

    public function test_edit_connection_new_secret_replaces_it(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $this->page()
            ->callAction($this->edit('connection'), data: [
                'credentials.client_secret' => 'brand-new-secret',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('brand-new-secret', Integration::for('microsoft')->credentials['client_secret']);
    }

    public function test_edit_access_saves_tenants_and_domains(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $this->page()
            ->mountAction($this->edit('access'))
            ->assertSchemaStateSet([
                'settings.tenants' => [self::TENANT],
                'settings.domains' => ['example.com'],
            ])
            ->fillForm([
                'settings.tenants' => [self::TENANT, self::OTHER_TENANT],
                'settings.domains' => ['@Example.org'],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $settings = Integration::for('microsoft')->settings;
        $this->assertSame([self::TENANT, self::OTHER_TENANT], $settings['tenants']);
        $this->assertSame(['example.org'], $settings['domains']);
        $this->assertFalse($settings['auto_register']);
    }

    public function test_edit_access_clearing_domains_fails_when_role_can_edit(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft(settings: [
            'auto_register' => true,
            'default_role_id' => $this->editingRole()->id,
        ]);
        $before = $this->storedRow();

        $this->page()
            ->callAction($this->edit('access'), data: ['settings.domains' => []])
            ->assertHasActionErrors(['settings.domains'])
            ->assertActionMounted($this->edit('access'));

        $this->assertEquals($before, $this->storedRow());
    }

    public function test_edit_new_users_switching_to_editing_role_requires_domains(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft(settings: ['domains' => []]);
        $before = $this->storedRow();

        $this->page()
            ->callAction($this->edit('newUsers'), data: [
                'settings.auto_register' => true,
                'settings.default_role_id' => $this->editingRole()->id,
            ])
            ->assertNotified('Changes not saved')
            ->assertHasActionErrors(['settings.domains'])
            ->assertActionMounted($this->edit('newUsers'));

        $this->assertEquals($before, $this->storedRow());
    }

    public function test_edit_new_users_saves(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();
        $editor = $this->editingRole();

        $this->page()
            ->callAction($this->edit('newUsers'), data: [
                'settings.auto_register' => true,
                'settings.default_role_id' => $editor->id,
            ])
            ->assertHasNoActionErrors();

        $settings = Integration::for('microsoft')->settings;
        $this->assertTrue($settings['auto_register']);
        $this->assertSame($editor->id, (int) $settings['default_role_id']);
        $this->assertSame(['example.com'], $settings['domains']);
    }

    public function test_turn_off_and_on(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();
        $definition = new MicrosoftIntegration;

        $this->page()
            ->assertActionVisible('turnOff')
            ->assertActionHidden('turnOn')
            ->callAction('turnOff')
            ->assertNotified('Microsoft 365 is off');

        $this->assertSame(IntegrationStatus::Off, IntegrationStatus::for(Integration::for('microsoft'), $definition));

        $this->page()
            ->assertActionVisible('turnOn')
            ->assertActionHidden('turnOff')
            ->callAction('turnOn')
            ->assertNotified('Microsoft 365 is on');

        $this->assertSame(IntegrationStatus::On, IntegrationStatus::for(Integration::for('microsoft'), $definition));
    }

    public function test_turn_off_works_when_stored_default_role_was_deleted(): void
    {
        $this->actAsSuperAdmin();
        $viewer = $this->viewerRole();
        $this->storeSetUpMicrosoft(settings: ['auto_register' => true, 'default_role_id' => $viewer->id]);
        $viewer->delete();
        $definition = new MicrosoftIntegration;

        $this->page()
            ->callAction('turnOff')
            ->assertNotified('Microsoft 365 is off');

        $this->assertSame(IntegrationStatus::Off, IntegrationStatus::for(Integration::for('microsoft'), $definition));

        $this->page()
            ->callAction('turnOn')
            ->assertNotified('Changes not saved');

        $this->assertSame(IntegrationStatus::Off, IntegrationStatus::for(Integration::for('microsoft'), $definition));
    }

    public function test_run_setup_again_links_to_the_wizard(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $this->page()->assertActionHasUrl('runSetup', IntegrationSetup::getUrl(['integration' => 'microsoft']));
    }

    public function test_actions_recheck_super_admin_access(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        $page = $this->page()->mountAction('turnOff');

        $this->actingAs(User::factory()->create());

        $page->callMountedAction()->assertForbidden();

        $this->assertTrue(Integration::for('microsoft')->enabled);
    }

    public function test_linked_users_count(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft();

        foreach (range(1, 3) as $i) {
            SocialiteUser::create([
                'user_id' => User::factory()->create()->id,
                'provider' => 'microsoft',
                'provider_id' => 'oid-'.$i,
                'tenant_id' => self::TENANT,
            ]);
        }
        SocialiteUser::create([
            'user_id' => User::factory()->create()->id,
            'provider' => 'google',
            'provider_id' => 'other',
        ]);

        $this->get('/integrations/microsoft')
            ->assertOk()
            ->assertSee('3 users have linked their Microsoft 365 account');
    }
}
