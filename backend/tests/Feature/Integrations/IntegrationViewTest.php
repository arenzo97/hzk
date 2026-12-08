<?php

namespace Tests\Feature\Integrations\IntegrationViewTest;

use App\Filament\Pages\IntegrationSetup;
use App\Filament\Pages\IntegrationView;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsSuperAdmin(): User
{
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $user = User::factory()->create();
    $user->assignRole($role);
    test()->actingAs($user);

    return $user;
}

function editingRole(): Role
{
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'Create:Page']));

    return $role;
}

function viewerRole(): Role
{
    return Role::create(['name' => 'viewer']);
}

/** @param array<string, mixed> $settings */
function storeSetUpMicrosoft(bool $enabled = true, array $settings = []): void
{
    Integration::for('microsoft')->fill([
        'enabled' => $enabled,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => $settings + ['tenants' => [TENANT], 'domains' => ['example.com'], 'auto_register' => false],
    ])->save();
}

function page(): Testable
{
    return Livewire::test(IntegrationView::class, ['integration' => 'microsoft']);
}

function edit(string $section): TestAction
{
    return TestAction::make('edit')->schemaComponent($section, 'content');
}

/** @return array<string, mixed> */
function storedRow(): array
{
    $integration = Integration::for('microsoft');

    return [
        'enabled' => $integration->enabled,
        'credentials' => $integration->credentials,
        'settings' => $integration->settings,
    ];
}

function status(): IntegrationStatus
{
    return IntegrationStatus::for(Integration::for('microsoft'), new MicrosoftIntegration);
}

it('forbids users who are not super admins', function () {
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);
    storeSetUpMicrosoft();

    $this->get('/integrations/microsoft')->assertForbidden();
});

it('404s an unknown integration', function () {
    actAsSuperAdmin();

    $this->get('/integrations/nope')->assertNotFound();
});

it('has the expected route name and url', function () {
    expect(IntegrationView::getUrl(['integration' => 'microsoft']))->toBe(url('/integrations/microsoft'))
        ->and(route('filament.admin.pages.integrations.view', ['integration' => 'microsoft']))->toBe(url('/integrations/microsoft'))
        ->and(IntegrationView::shouldRegisterNavigation())->toBeFalse();
});

it('redirects to setup when not set up', function () {
    actAsSuperAdmin();

    $this->get('/integrations/microsoft')->assertRedirect(IntegrationSetup::getUrl(['integration' => 'microsoft']));
});

it('does not let the browser change the integration key', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft();

    expect(fn () => page()->set('integration', 'other'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('shows the sections without the secret value', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft(settings: [
        'tenants' => [TENANT, OTHER_TENANT],
        'auto_register' => true,
        'default_role_id' => viewerRole()->id,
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

    page()
        ->assertSee('2 tenants')
        ->assertDontSee('super-secret')
        ->mountAction(edit('connection'))
        ->assertActionMounted(edit('connection'))
        ->assertSchemaStateSet([
            'credentials.client_id' => 'client-123',
            'credentials.client_secret' => null,
            'credentials.secret_expires_at' => '2027-06-01',
        ])
        ->assertDontSee('super-secret');
});

describe('editing', function () {
    it('keeps the secret when the connection is saved with it blank', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft();

        page()
            ->callAction(edit('connection'), data: [
                'credentials.client_id' => 'client-456',
                'credentials.client_secret' => null,
                'credentials.secret_expires_at' => '2028-01-31',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $integration = Integration::for('microsoft');
        expect($integration->credentials)->toMatchArray([
            'client_id' => 'client-456',
            'client_secret' => 'super-secret',
            'secret_expires_at' => '2028-01-31',
        ])
            ->and($integration->settings['tenants'])->toBe([TENANT])
            ->and($integration->enabled)->toBeTrue();
    });

    it('replaces the secret with a new one', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft();

        page()
            ->callAction(edit('connection'), data: [
                'credentials.client_secret' => 'brand-new-secret',
            ])
            ->assertHasNoActionErrors();

        expect(Integration::for('microsoft')->credentials['client_secret'])->toBe('brand-new-secret');
    });

    it('saves tenants and domains', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft();

        page()
            ->mountAction(edit('access'))
            ->assertSchemaStateSet([
                'settings.tenants' => [TENANT],
                'settings.domains' => ['example.com'],
            ])
            ->fillForm([
                'settings.tenants' => [TENANT, OTHER_TENANT],
                'settings.domains' => ['@Example.org'],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect(Integration::for('microsoft')->settings)
            ->tenants->toBe([TENANT, OTHER_TENANT])
            ->domains->toBe(['example.org'])
            ->auto_register->toBeFalse();
    });

    it('fails to clear the domains when the default role can edit', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft(settings: [
            'auto_register' => true,
            'default_role_id' => editingRole()->id,
        ]);
        $before = storedRow();

        page()
            ->callAction(edit('access'), data: ['settings.domains' => []])
            ->assertHasActionErrors(['settings.domains'])
            ->assertActionMounted(edit('access'));

        expect(storedRow())->toEqual($before);
    });

    it('requires domains when new users switch to an editing role', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft(settings: ['domains' => []]);
        $before = storedRow();

        page()
            ->callAction(edit('newUsers'), data: [
                'settings.auto_register' => true,
                'settings.default_role_id' => editingRole()->id,
            ])
            ->assertNotified('Changes not saved')
            ->assertHasActionErrors(['settings.domains'])
            ->assertActionMounted(edit('newUsers'));

        expect(storedRow())->toEqual($before);
    });

    it('saves the new users settings', function () {
        actAsSuperAdmin();
        storeSetUpMicrosoft();
        $editor = editingRole();

        page()
            ->callAction(edit('newUsers'), data: [
                'settings.auto_register' => true,
                'settings.default_role_id' => $editor->id,
            ])
            ->assertHasNoActionErrors();

        $settings = Integration::for('microsoft')->settings;
        expect($settings['auto_register'])->toBeTrue()
            ->and((int) $settings['default_role_id'])->toBe($editor->id)
            ->and($settings['domains'])->toBe(['example.com']);
    });
});

it('turns off and on', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft();

    page()
        ->assertActionVisible('turnOff')
        ->assertActionHidden('turnOn')
        ->callAction('turnOff')
        ->assertNotified('Microsoft 365 is off');

    expect(status())->toBe(IntegrationStatus::Off);

    page()
        ->assertActionVisible('turnOn')
        ->assertActionHidden('turnOff')
        ->callAction('turnOn')
        ->assertNotified('Microsoft 365 is on');

    expect(status())->toBe(IntegrationStatus::On);
});

it('still turns off when the stored default role was deleted', function () {
    actAsSuperAdmin();
    $viewer = viewerRole();
    storeSetUpMicrosoft(settings: ['auto_register' => true, 'default_role_id' => $viewer->id]);
    $viewer->delete();

    page()
        ->callAction('turnOff')
        ->assertNotified('Microsoft 365 is off');

    expect(status())->toBe(IntegrationStatus::Off);

    page()
        ->callAction('turnOn')
        ->assertNotified('Changes not saved');

    expect(status())->toBe(IntegrationStatus::Off);
});

it('links "run setup again" to the wizard', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft();

    page()->assertActionHasUrl('runSetup', IntegrationSetup::getUrl(['integration' => 'microsoft']));
});

it('rechecks super admin access when an action runs', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft();

    $page = page()->mountAction('turnOff');

    $this->actingAs(User::factory()->create());

    $page->callMountedAction()->assertForbidden();

    expect(Integration::for('microsoft')->enabled)->toBeTrue();
});

it('counts the linked users', function () {
    actAsSuperAdmin();
    storeSetUpMicrosoft();

    foreach (range(1, 3) as $i) {
        SocialiteUser::create([
            'user_id' => User::factory()->create()->id,
            'provider' => 'microsoft',
            'provider_id' => 'oid-'.$i,
            'tenant_id' => TENANT,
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
});
