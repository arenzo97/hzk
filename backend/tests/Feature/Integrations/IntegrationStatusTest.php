<?php

namespace Tests\Feature\Integrations\IntegrationStatusTest;

use App\Filament\Pages\Auth\EditProfile;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationStatus;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

const TENANT = '11111111-1111-1111-1111-111111111111';

function save(array $attributes = []): Integration
{
    $integration = Integration::for('microsoft')->fill(array_merge([
        'enabled' => true,
        'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
        'settings' => ['tenants' => [TENANT]],
    ], $attributes));
    $integration->save();

    return $integration;
}

function statusFor(Integration $integration): IntegrationStatus
{
    return IntegrationStatus::for($integration, new MicrosoftIntegration);
}

function corruptCredentials(): void
{
    DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'garbage']);
}

function credentialsExpiring(mixed $date): array
{
    return ['client_id' => 'a', 'client_secret' => 'b', 'secret_expires_at' => $date];
}

it('is not set up when missing or incomplete', function () {
    expect(statusFor(Integration::for('microsoft')))->toBe(IntegrationStatus::NotSetUp);

    $noTenant = save(['settings' => ['tenants' => []]]);
    expect(statusFor($noTenant))->toBe(IntegrationStatus::NotSetUp);

    save();
    corruptCredentials();
    expect(statusFor(Integration::for('microsoft')))->toBe(IntegrationStatus::NotSetUp);
});

it('is off or on once set up', function () {
    expect(statusFor(save(['enabled' => false])))->toBe(IntegrationStatus::Off)
        ->and(statusFor(save(['enabled' => true])))->toBe(IntegrationStatus::On);
});

it('flags a secret expiring within 30 days or already expired', function () {
    expect(save(['credentials' => credentialsExpiring(now()->addDays(10)->toDateString())])->secretExpiresSoon())->toBeTrue()
        ->and(save(['credentials' => credentialsExpiring(now()->subDays(3)->toDateString())])->secretExpiresSoon())->toBeTrue()
        ->and(save(['credentials' => credentialsExpiring(now()->addDays(40)->toDateString())])->secretExpiresSoon())->toBeFalse()
        ->and(save(['credentials' => credentialsExpiring(null)])->secretExpiresSoon())->toBeFalse();
});

it('does not flag an unparseable secret expiry', function () {
    expect(save(['credentials' => credentialsExpiring('not-a-date')])->secretExpiresSoon())->toBeFalse()
        ->and(save(['credentials' => credentialsExpiring(['2020-01-01'])])->secretExpiresSoon())->toBeFalse();
});

it('is usable only when enabled and set up', function () {
    $registry = new IntegrationRegistry;

    expect($registry->usable('microsoft'))->toBeFalse()
        ->and($registry->usable('unknown'))->toBeFalse();

    save(['enabled' => false]);
    expect($registry->usable('microsoft'))->toBeFalse();

    save(['enabled' => true, 'settings' => ['tenants' => []]]);
    expect($registry->usable('microsoft'))->toBeFalse();

    save(['settings' => ['tenants' => [TENANT]]]);
    expect($registry->usable('microsoft'))->toBeTrue();
});

it('hides the profile link when credentials are unreadable', function () {
    Filament::setCurrentPanel('admin');
    save();
    $this->actingAs(User::factory()->create());

    Livewire::test(EditProfile::class)
        ->assertActionExists(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));

    corruptCredentials();

    Livewire::test(EditProfile::class)
        ->assertActionDoesNotExist(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));
});
