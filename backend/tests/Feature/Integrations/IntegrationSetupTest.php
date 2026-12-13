<?php

namespace Tests\Feature\Integrations\IntegrationSetupTest;

use App\Filament\Pages\IntegrationSetup;
use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsSuperAdmin(): void
{
    test()->superAdminRole = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $user = User::factory()->create();
    $user->assignRole(test()->superAdminRole);
    test()->actingAs($user);
}

function editingRole(): Role
{
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'Create:Page']));

    return $role;
}

function wizard(): Testable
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
function walkToReview(Testable $wizard, array $credentials = [], array $access = [], array $newUsers = []): Testable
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
            'settings.tenants' => [TENANT],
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

function storeSetUpMicrosoft(bool $enabled = true): void
{
    Integration::for('microsoft')->fill([
        'enabled' => $enabled,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => ['tenants' => [TENANT], 'domains' => ['example.com'], 'auto_register' => false],
    ])->save();
}

function status(Integration $integration): IntegrationStatus
{
    return IntegrationStatus::for($integration, new MicrosoftIntegration);
}

it('forbids users who are not super admins', function () {
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);

    $this->get('/integrations/microsoft/setup')->assertForbidden();
});

it('404s an unknown integration', function () {
    actAsSuperAdmin();

    $this->get('/integrations/nope/setup')->assertNotFound();
});

it('has the expected route name and url', function () {
    expect(IntegrationSetup::getUrl(['integration' => 'microsoft']))->toBe(url('/integrations/microsoft/setup'))
        ->and(route('filament.admin.pages.integrations.setup', ['integration' => 'microsoft']))->toBe(url('/integrations/microsoft/setup'))
        ->and(IntegrationSetup::shouldRegisterNavigation())->toBeFalse();
});

it('shows five steps and the redirect uris', function () {
    actAsSuperAdmin();

    $this->get('/integrations/microsoft/setup')
        ->assertOk()
        ->assertSeeInOrder(['Register the app', 'Credentials', 'Who can sign in', 'New users', 'Review'])
        ->assertSee('Turn on now')
        ->assertSee('Finish setup')
        ->assertSee('wire:click="finish"', false);

    wizard()
        ->assertWizardStepExists(5)
        ->assertFormSet([
            'redirect_sign_in' => route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft']),
            'redirect_link' => route('filament.admin.integrations.link.callback', ['provider' => 'microsoft']),
            'redirect_portal' => route('socialite.filament.portal.oauth.callback', ['provider' => 'microsoft']),
        ])
        ->assertFormFieldExists('redirect_portal', fn (TextInput $field): bool => $field->isReadOnly() && $field->isCopyable())
        ->assertFormFieldExists('redirect_sign_in', fn (TextInput $field): bool => $field->isReadOnly() && $field->isCopyable())
        ->assertFormFieldExists('redirect_link', fn (TextInput $field): bool => $field->isReadOnly() && $field->isCopyable())
        ->assertFormSet(['turn_on' => true])
        ->assertFormFieldDoesNotExist('enabled');
});

it('saves and turns on when the wizard is completed', function () {
    actAsSuperAdmin();

    walkToReview(wizard())
        ->call('finish')
        ->assertHasNoFormErrors()
        ->assertNotified('Microsoft 365 is set up')
        ->assertRedirect(url('/integrations/microsoft'));

    $integration = Integration::for('microsoft');
    expect(status($integration))->toBe(IntegrationStatus::On)
        ->and($integration->credentials)->toMatchArray(['client_id' => 'client-123', 'client_secret' => 'super-secret'])
        ->and($integration->settings['tenants'])->toBe([TENANT])
        ->and($integration->settings['domains'])->toBe(['example.com']);

    $raw = DB::table('integrations')->where('key', 'microsoft')->value('credentials');
    expect((string) $raw)->not->toContain('super-secret');
});

it('saves as off when "turn on now" is unticked', function () {
    actAsSuperAdmin();

    walkToReview(wizard())
        ->fillForm(['turn_on' => false])
        ->call('finish')
        ->assertHasNoFormErrors()
        ->assertRedirect(url('/integrations/microsoft'));

    expect(status(Integration::for('microsoft')))->toBe(IntegrationStatus::Off);
});

it('saves nothing until finish', function () {
    actAsSuperAdmin();

    walkToReview(wizard());

    expect(Integration::count())->toBe(0);
});

it('validates each step before moving on', function () {
    actAsSuperAdmin();

    wizard()
        ->goToWizardStep(2)
        ->assertWizardCurrentStep(2)
        ->goToWizardStep(3)
        ->assertHasFormErrors(['credentials.client_id' => 'required', 'credentials.client_secret' => 'required'])
        ->assertWizardCurrentStep(2);
});

it('requires a default role when auto-register is on', function () {
    actAsSuperAdmin();

    wizard()
        ->goToWizardStep(2)
        ->fillForm(['credentials.client_id' => 'client-123', 'credentials.client_secret' => 'super-secret'])
        ->goToWizardStep(3)
        ->fillForm(['settings.tenants' => [TENANT]])
        ->goToWizardStep(4)
        ->fillForm(['settings.auto_register' => true, 'settings.default_role_id' => null])
        ->goToWizardStep(5)
        ->assertHasFormErrors(['settings.default_role_id' => 'required'])
        ->assertWizardCurrentStep(4);

    expect(Integration::count())->toBe(0);
});

it('enforces the domains rule', function () {
    actAsSuperAdmin();
    $editor = editingRole();

    walkToReview(
        wizard(),
        access: ['settings.domains' => []],
        newUsers: ['settings.auto_register' => true, 'settings.default_role_id' => $editor->id],
    )
        ->call('finish')
        ->assertHasFormErrors(['settings.domains'])
        ->assertNotified('Setup not saved')
        ->assertNoRedirect();

    expect(Integration::count())->toBe(0);
});

it('shows writer errors that have no matching field', function () {
    actAsSuperAdmin();

    $this->mock(IntegrationSettingsWriter::class)
        ->shouldReceive('save')
        ->andThrow(ValidationException::withMessages([
            'enabled' => 'Finish setting up Microsoft 365 before turning it on.',
            'settings.domains' => 'Add at least one email domain: new users get a role that can edit content.',
        ]));

    walkToReview(wizard())
        ->call('finish')
        ->assertHasFormErrors(['turn_on', 'settings.domains'])
        ->assertNotified('Setup not saved')
        ->assertNoRedirect();
});

it('rejects the super admin as the default role', function () {
    actAsSuperAdmin();
    $editor = editingRole();
    $superAdminId = $this->superAdminRole->id;

    wizard()
        ->assertFormFieldExists('settings.default_role_id', function (Select $field) use ($superAdminId, $editor): bool {
            $options = $field->getOptions();

            return ! array_key_exists($superAdminId, $options) && array_key_exists($editor->id, $options);
        })
        ->goToWizardStep(2)
        ->fillForm(['credentials.client_id' => 'client-123', 'credentials.client_secret' => 'super-secret'])
        ->goToWizardStep(3)
        ->fillForm(['settings.tenants' => [TENANT], 'settings.domains' => ['example.com']])
        ->goToWizardStep(4)
        ->fillForm(['settings.auto_register' => true, 'settings.default_role_id' => $superAdminId])
        ->goToWizardStep(5)
        ->assertHasFormErrors(['settings.default_role_id'])
        ->call('finish')
        ->assertHasFormErrors(['settings.default_role_id']);

    expect(Integration::count())->toBe(0);
});

it('does not let the browser change the integration key', function () {
    actAsSuperAdmin();

    expect(fn () => wizard()->set('integration', 'other'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('prefills a rerun without the secret and keeps the secret when left blank', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft(enabled: true);

    $this->get('/integrations/microsoft/setup')
        ->assertOk()
        ->assertDontSee('super-secret');

    $wizard = wizard()
        ->assertFormSet([
            'credentials.client_id' => 'client-123',
            'credentials.client_secret' => null,
            'credentials.secret_expires_at' => '2027-06-01',
            'settings.tenants' => [TENANT],
            'settings.domains' => ['example.com'],
            'settings.auto_register' => false,
            'turn_on' => true,
        ])
        ->assertDontSee('super-secret');

    walkToReview($wizard, credentials: ['credentials.client_id' => 'client-456', 'credentials.client_secret' => null])
        ->call('finish')
        ->assertHasNoFormErrors()
        ->assertRedirect(url('/integrations/microsoft'));

    $integration = Integration::for('microsoft');
    expect($integration->credentials)->toMatchArray(['client_id' => 'client-456', 'client_secret' => 'super-secret'])
        ->and($integration->enabled)->toBeTrue();
});

it('keeps a switched-off integration off on a rerun', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft(enabled: false);

    $wizard = wizard()->assertFormSet(['turn_on' => false]);

    walkToReview($wizard, credentials: ['credentials.client_secret' => null])
        ->call('finish')
        ->assertHasNoFormErrors()
        ->assertRedirect(url('/integrations/microsoft'));

    $integration = Integration::for('microsoft');
    expect($integration->enabled)->toBeFalse()
        ->and(status($integration))->toBe(IntegrationStatus::Off);
});

it('defaults "turn on now" to on for a first setup', function () {
    actAsSuperAdmin();

    wizard()->assertFormSet(['turn_on' => true]);
});
