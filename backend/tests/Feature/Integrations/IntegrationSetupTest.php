<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\IntegrationSetup;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationSetupTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private Role $superAdminRole;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    private function actAsSuperAdmin(): void
    {
        $this->superAdminRole = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create();
        $user->assignRole($this->superAdminRole);
        $this->actingAs($user);
    }

    private function editingRole(): Role
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'Create:Page']));

        return $role;
    }

    private function wizard(): Testable
    {
        return Livewire::test(IntegrationSetup::class, ['integration' => 'microsoft']);
    }

    /**
     * Fills steps 2–4 and moves on to the Review step.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>  $access
     * @param  array<string, mixed>  $newUsers
     */
    private function walkToReview(Testable $wizard, array $credentials = [], array $access = [], array $newUsers = []): Testable
    {
        return $wizard
            ->goToWizardStep(2)
            ->fillForm($credentials + [
                'credentials.client_id' => 'client-123',
                'credentials.client_secret' => 'super-secret',
                'credentials.secret_expires_at' => '2027-06-01',
            ])
            ->goToWizardStep(3)
            ->assertHasNoFormErrors()
            ->fillForm($access + [
                'settings.tenants' => [self::TENANT],
                'settings.domains' => ['example.com'],
            ])
            ->goToWizardStep(4)
            ->assertHasNoFormErrors()
            ->fillForm($newUsers + [
                'settings.auto_register' => false,
            ])
            ->goToWizardStep(5)
            ->assertHasNoFormErrors()
            ->assertWizardCurrentStep(5);
    }

    private function storeSetUpMicrosoft(bool $enabled = true): void
    {
        Integration::for('microsoft')->fill([
            'enabled' => $enabled,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => ['tenants' => [self::TENANT], 'domains' => ['example.com'], 'auto_register' => false],
        ])->save();
    }

    public function test_non_super_admin_gets_403(): void
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        $this->get('/integrations/microsoft/setup')->assertForbidden();
    }

    public function test_unknown_integration_404(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations/nope/setup')->assertNotFound();
    }

    public function test_route_name_and_url(): void
    {
        $this->assertSame(url('/integrations/microsoft/setup'), IntegrationSetup::getUrl(['integration' => 'microsoft']));
        $this->assertSame(url('/integrations/microsoft/setup'), route('filament.admin.pages.integrations.setup', ['integration' => 'microsoft']));
        $this->assertFalse(IntegrationSetup::shouldRegisterNavigation());
    }

    public function test_page_shows_five_steps_and_redirect_uris(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations/microsoft/setup')
            ->assertOk()
            ->assertSeeInOrder(['Register the app', 'Credentials', 'Who can sign in', 'New users', 'Review'])
            ->assertSee('Turn on now')
            ->assertSee('Finish setup')
            ->assertSee('wire:click="finish"', false);

        $this->wizard()
            ->assertWizardStepExists(5)
            ->assertFormSet([
                'redirect_sign_in' => route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft']),
                'redirect_link' => route('filament.admin.integrations.link.callback', ['provider' => 'microsoft']),
            ])
            ->assertFormFieldExists('redirect_sign_in', fn (TextInput $field): bool => $field->isReadOnly() && $field->isCopyable())
            ->assertFormFieldExists('redirect_link', fn (TextInput $field): bool => $field->isReadOnly() && $field->isCopyable())
            ->assertFormSet(['turn_on' => true])
            ->assertFormFieldDoesNotExist('enabled');
    }

    public function test_completing_wizard_saves_and_turns_on(): void
    {
        $this->actAsSuperAdmin();

        $this->walkToReview($this->wizard())
            ->call('finish')
            ->assertHasNoFormErrors()
            ->assertNotified('Microsoft 365 is set up')
            ->assertRedirect(url('/integrations/microsoft'));

        $integration = Integration::for('microsoft');
        $this->assertSame(IntegrationStatus::On, IntegrationStatus::for($integration, new MicrosoftIntegration));
        $this->assertSame('client-123', $integration->credentials['client_id']);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
        $this->assertSame([self::TENANT], $integration->settings['tenants']);
        $this->assertSame(['example.com'], $integration->settings['domains']);

        $raw = DB::table('integrations')->where('key', 'microsoft')->value('credentials');
        $this->assertStringNotContainsString('super-secret', (string) $raw);
    }

    public function test_turn_on_now_off_saves_as_off(): void
    {
        $this->actAsSuperAdmin();

        $this->walkToReview($this->wizard())
            ->fillForm(['turn_on' => false])
            ->call('finish')
            ->assertHasNoFormErrors()
            ->assertRedirect(url('/integrations/microsoft'));

        $integration = Integration::for('microsoft');
        $this->assertSame(IntegrationStatus::Off, IntegrationStatus::for($integration, new MicrosoftIntegration));
    }

    public function test_nothing_saved_until_finish(): void
    {
        $this->actAsSuperAdmin();

        $this->walkToReview($this->wizard());

        $this->assertSame(0, Integration::count());
    }

    public function test_steps_validate_before_moving_on(): void
    {
        $this->actAsSuperAdmin();

        $this->wizard()
            ->goToWizardStep(2)
            ->assertWizardCurrentStep(2)
            ->goToWizardStep(3)
            ->assertHasFormErrors(['credentials.client_id' => 'required', 'credentials.client_secret' => 'required'])
            ->assertWizardCurrentStep(2);
    }

    public function test_default_role_required_when_auto_register_is_on(): void
    {
        $this->actAsSuperAdmin();

        $this->wizard()
            ->goToWizardStep(2)
            ->fillForm(['credentials.client_id' => 'client-123', 'credentials.client_secret' => 'super-secret'])
            ->goToWizardStep(3)
            ->fillForm(['settings.tenants' => [self::TENANT]])
            ->goToWizardStep(4)
            ->fillForm(['settings.auto_register' => true, 'settings.default_role_id' => null])
            ->goToWizardStep(5)
            ->assertHasFormErrors(['settings.default_role_id' => 'required'])
            ->assertWizardCurrentStep(4);

        $this->assertSame(0, Integration::count());
    }

    public function test_wizard_enforces_domains_rule(): void
    {
        $this->actAsSuperAdmin();
        $editor = $this->editingRole();

        $this->walkToReview(
            $this->wizard(),
            access: ['settings.domains' => []],
            newUsers: ['settings.auto_register' => true, 'settings.default_role_id' => $editor->id],
        )
            ->call('finish')
            ->assertHasFormErrors(['settings.domains'])
            ->assertNotified('Setup not saved')
            ->assertNoRedirect();

        $this->assertSame(0, Integration::count());
    }

    public function test_writer_errors_without_a_matching_field_are_shown(): void
    {
        $this->actAsSuperAdmin();

        $this->mock(IntegrationSettingsWriter::class)
            ->shouldReceive('save')
            ->andThrow(ValidationException::withMessages([
                'enabled' => 'Finish setting up Microsoft 365 before turning it on.',
                'settings.domains' => 'Add at least one email domain: new users get a role that can edit content.',
            ]));

        $this->walkToReview($this->wizard())
            ->call('finish')
            ->assertHasFormErrors(['turn_on', 'settings.domains'])
            ->assertNotified('Setup not saved')
            ->assertNoRedirect();
    }

    public function test_wizard_rejects_super_admin_default_role(): void
    {
        $this->actAsSuperAdmin();
        $editor = $this->editingRole();
        $superAdminId = $this->superAdminRole->id;

        $wizard = $this->wizard()
            ->assertFormFieldExists('settings.default_role_id', function (Select $field) use ($superAdminId, $editor): bool {
                $options = $field->getOptions();

                return ! array_key_exists($superAdminId, $options) && array_key_exists($editor->id, $options);
            });

        $wizard
            ->goToWizardStep(2)
            ->fillForm(['credentials.client_id' => 'client-123', 'credentials.client_secret' => 'super-secret'])
            ->goToWizardStep(3)
            ->fillForm(['settings.tenants' => [self::TENANT], 'settings.domains' => ['example.com']])
            ->goToWizardStep(4)
            ->fillForm(['settings.auto_register' => true, 'settings.default_role_id' => $superAdminId])
            ->goToWizardStep(5)
            ->assertHasFormErrors(['settings.default_role_id'])
            ->call('finish')
            ->assertHasFormErrors(['settings.default_role_id']);

        $this->assertSame(0, Integration::count());
    }

    public function test_integration_key_cannot_be_changed_from_the_browser(): void
    {
        $this->actAsSuperAdmin();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->wizard()->set('integration', 'other');
    }

    public function test_rerun_prefills_without_secret_and_blank_secret_keeps_it(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft(enabled: true);

        $this->get('/integrations/microsoft/setup')
            ->assertOk()
            ->assertDontSee('super-secret');

        $wizard = $this->wizard()
            ->assertFormSet([
                'credentials.client_id' => 'client-123',
                'credentials.client_secret' => null,
                'credentials.secret_expires_at' => '2027-06-01',
                'settings.tenants' => [self::TENANT],
                'settings.domains' => ['example.com'],
                'settings.auto_register' => false,
                'turn_on' => true,
            ])
            ->assertDontSee('super-secret');

        $this->walkToReview($wizard, credentials: ['credentials.client_id' => 'client-456', 'credentials.client_secret' => null])
            ->call('finish')
            ->assertHasNoFormErrors()
            ->assertRedirect(url('/integrations/microsoft'));

        $integration = Integration::for('microsoft');
        $this->assertSame('client-456', $integration->credentials['client_id']);
        $this->assertSame('super-secret', $integration->credentials['client_secret']);
        $this->assertTrue($integration->enabled);
    }

    public function test_rerun_keeps_a_switched_off_integration_off(): void
    {
        $this->actAsSuperAdmin();
        $this->storeSetUpMicrosoft(enabled: false);

        $wizard = $this->wizard()->assertFormSet(['turn_on' => false]);

        $this->walkToReview($wizard, credentials: ['credentials.client_secret' => null])
            ->call('finish')
            ->assertHasNoFormErrors()
            ->assertRedirect(url('/integrations/microsoft'));

        $integration = Integration::for('microsoft');
        $this->assertFalse($integration->enabled);
        $this->assertSame(IntegrationStatus::Off, IntegrationStatus::for($integration, new MicrosoftIntegration));
    }

    public function test_first_setup_defaults_turn_on_now_to_on(): void
    {
        $this->actAsSuperAdmin();

        $this->wizard()->assertFormSet(['turn_on' => true]);
    }
}
