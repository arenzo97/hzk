<?php

namespace Tests\Feature\Integrations\IntegrationsPageTest;

use App\Filament\Pages\Integrations;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsSuperAdmin(): void
{
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $user = User::factory()->create();
    $user->assignRole($role);
    test()->actingAs($user);
}

/**
 * @param  array<string, mixed>  $credentials
 * @param  array<string, mixed>  $settings
 */
function setUpMicrosoft(bool $enabled = true, array $credentials = [], array $settings = []): void
{
    Integration::for('microsoft')->fill([
        'enabled' => $enabled,
        'credentials' => $credentials + ['client_id' => 'client-123', 'client_secret' => 'super-secret'],
        'settings' => $settings + ['tenants' => [TENANT]],
    ])->save();
}

/** @return array<int, array{label: string, on: bool}> */
function capabilities(): array
{
    return Livewire::test(Integrations::class)->instance()->getCards()[0]['capabilities'];
}

it('lists sign-in and email capabilities with their state on the card', function () {
    actAsSuperAdmin();

    expect(capabilities())->toBe([['label' => 'Sign-in', 'on' => false], ['label' => 'Email', 'on' => false]]);

    setUpMicrosoft(enabled: false, settings: ['mail_from_address' => 'noreply@example.com', 'mail_enabled' => true]);

    expect(capabilities())->toBe([['label' => 'Sign-in', 'on' => false], ['label' => 'Email', 'on' => true]]);

    setUpMicrosoft(settings: ['mail_from_address' => 'noreply@example.com', 'mail_enabled' => false]);

    expect(capabilities())->toBe([['label' => 'Sign-in', 'on' => true], ['label' => 'Email', 'on' => false]]);

    $this->get('/integrations')
        ->assertSeeText('Sign-in: on')
        ->assertSeeText('Email: off');
});

it('mentions email in the card description', function () {
    actAsSuperAdmin();

    $this->get('/integrations')->assertSee('Let editors sign in, and send admin email, with Microsoft 365.');
});

it('forbids users who are not super admins', function () {
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);

    $this->get('/integrations')->assertForbidden();
});

it('lists the microsoft card with its logo and status', function () {
    actAsSuperAdmin();

    $this->get('/integrations')
        ->assertOk()
        ->assertSee('Microsoft 365')
        ->assertSee('/images/integrations/microsoft.svg')
        ->assertSee('Not set up')
        ->assertSee('Sign-in');
});

it('links the card to setup until set up, then to the view page', function () {
    actAsSuperAdmin();

    $this->get('/integrations')->assertSee(url('/integrations/microsoft/setup'), false);

    setUpMicrosoft();

    $this->get('/integrations')
        ->assertSee('href="'.url('/integrations/microsoft').'"', false)
        ->assertDontSee(url('/integrations/microsoft/setup'), false)
        ->assertSee('On');
});

it('shows the expiry badge within 30 days', function () {
    actAsSuperAdmin();
    setUpMicrosoft(true, ['secret_expires_at' => now()->addDays(10)->toDateString()]);

    $this->get('/integrations')->assertSee('Secret expires soon');
});

it('hides the expiry badge when expiry is far off', function () {
    actAsSuperAdmin();
    setUpMicrosoft(true, ['secret_expires_at' => now()->addDays(90)->toDateString()]);

    $this->get('/integrations')->assertDontSee('Secret expires soon');
});

it('still routes link requests to the link controller', function () {
    setUpMicrosoft();
    $this->actingAs(User::factory()->create()->assignRole(Role::create(['name' => 'editor'])));

    $this->get('/integrations/microsoft/link')->assertStatus(302);
});
