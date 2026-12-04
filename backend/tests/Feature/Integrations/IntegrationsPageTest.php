<?php

namespace Tests\Feature\Integrations;

use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function actAsSuperAdmin(): void
    {
        $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
    }

    /** @param array<string, mixed> $credentials */
    private function setUpMicrosoft(bool $enabled = true, array $credentials = []): void
    {
        Integration::for('microsoft')->fill([
            'enabled' => $enabled,
            'credentials' => $credentials + ['client_id' => 'client-123', 'client_secret' => 'super-secret'],
            'settings' => ['tenants' => [self::TENANT]],
        ])->save();
    }

    public function test_non_super_admin_gets_403(): void
    {
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        $this->get('/integrations')->assertForbidden();
    }

    public function test_index_lists_microsoft_card_with_logo_and_status(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations')
            ->assertOk()
            ->assertSee('Microsoft 365')
            ->assertSee('/images/integrations/microsoft.svg')
            ->assertSee('Not set up')
            ->assertSee('Sign-in');
    }

    public function test_card_links_to_setup_when_not_set_up_and_to_view_when_set_up(): void
    {
        $this->actAsSuperAdmin();

        $this->get('/integrations')->assertSee(url('/integrations/microsoft/setup'), false);

        $this->setUpMicrosoft();

        $this->get('/integrations')
            ->assertSee('href="'.url('/integrations/microsoft').'"', false)
            ->assertDontSee(url('/integrations/microsoft/setup'), false)
            ->assertSee('On');
    }

    public function test_expiry_badge_shown_within_30_days(): void
    {
        $this->actAsSuperAdmin();
        $this->setUpMicrosoft(true, ['secret_expires_at' => now()->addDays(10)->toDateString()]);

        $this->get('/integrations')->assertSee('Secret expires soon');
    }

    public function test_expiry_badge_hidden_when_far_off(): void
    {
        $this->actAsSuperAdmin();
        $this->setUpMicrosoft(true, ['secret_expires_at' => now()->addDays(90)->toDateString()]);

        $this->get('/integrations')->assertDontSee('Secret expires soon');
    }

    public function test_link_route_still_reaches_link_controller(): void
    {
        $this->setUpMicrosoft();
        $this->actingAs(User::factory()->create());

        $this->get('/integrations/microsoft/link')->assertStatus(302);
    }
}
