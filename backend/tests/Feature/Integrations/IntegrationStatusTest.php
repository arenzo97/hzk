<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\Auth\EditProfile;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class IntegrationStatusTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-1111-1111-111111111111';

    private function save(array $attributes = []): Integration
    {
        $integration = Integration::for('microsoft')->fill(array_merge([
            'enabled' => true,
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => ['tenants' => [self::TENANT]],
        ], $attributes));
        $integration->save();

        return $integration;
    }

    private function statusFor(Integration $integration): IntegrationStatus
    {
        return IntegrationStatus::for($integration, new MicrosoftIntegration);
    }

    private function corruptCredentials(): void
    {
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'garbage']);
    }

    public function test_status_not_set_up_when_missing_or_incomplete(): void
    {
        $this->assertSame(IntegrationStatus::NotSetUp, $this->statusFor(Integration::for('microsoft')));

        $noTenant = $this->save(['settings' => ['tenants' => []]]);
        $this->assertSame(IntegrationStatus::NotSetUp, $this->statusFor($noTenant));

        $this->save();
        $this->corruptCredentials();
        $this->assertSame(IntegrationStatus::NotSetUp, $this->statusFor(Integration::for('microsoft')));
    }

    public function test_status_off_and_on(): void
    {
        $this->assertSame(IntegrationStatus::Off, $this->statusFor($this->save(['enabled' => false])));
        $this->assertSame(IntegrationStatus::On, $this->statusFor($this->save(['enabled' => true])));
    }

    public function test_secret_expires_soon_within_30_days(): void
    {
        $creds = fn ($date) => ['client_id' => 'a', 'client_secret' => 'b', 'secret_expires_at' => $date];

        $this->assertTrue($this->save(['credentials' => $creds(now()->addDays(10)->toDateString())])->secretExpiresSoon());
        $this->assertTrue($this->save(['credentials' => $creds(now()->subDays(3)->toDateString())])->secretExpiresSoon());
        $this->assertFalse($this->save(['credentials' => $creds(now()->addDays(40)->toDateString())])->secretExpiresSoon());
        $this->assertFalse($this->save(['credentials' => $creds(null)])->secretExpiresSoon());
    }

    public function test_secret_expires_soon_is_false_for_unparseable_values(): void
    {
        $creds = fn ($date) => ['client_id' => 'a', 'client_secret' => 'b', 'secret_expires_at' => $date];

        $this->assertFalse($this->save(['credentials' => $creds('not-a-date')])->secretExpiresSoon());
        $this->assertFalse($this->save(['credentials' => $creds(['2020-01-01'])])->secretExpiresSoon());
    }

    public function test_usable_requires_enabled_and_set_up(): void
    {
        $registry = new IntegrationRegistry;

        $this->assertFalse($registry->usable('microsoft'));
        $this->assertFalse($registry->usable('unknown'));

        $this->save(['enabled' => false]);
        $this->assertFalse($registry->usable('microsoft'));

        $this->save(['enabled' => true, 'settings' => ['tenants' => []]]);
        $this->assertFalse($registry->usable('microsoft'));

        $this->save(['settings' => ['tenants' => [self::TENANT]]]);
        $this->assertTrue($registry->usable('microsoft'));
    }

    public function test_profile_hides_link_when_credentials_unreadable(): void
    {
        Filament::setCurrentPanel('admin');
        $this->save();
        $this->actingAs(User::factory()->create());

        Livewire::test(EditProfile::class)
            ->assertActionExists(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));

        $this->corruptCredentials();

        Livewire::test(EditProfile::class)
            ->assertActionDoesNotExist(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));
    }
}
