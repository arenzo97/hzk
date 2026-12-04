<?php

namespace App\Integrations\Microsoft;

use App\Integrations\Contracts\SignInIntegration;
use App\Models\Integration;
use Filament\Forms\Components\TagsInput;
use Filament\Schemas\Components\Utilities\Get;
use Laravel\Socialite\Contracts\User;
use SocialiteProviders\Microsoft\Provider;

class MicrosoftIntegration implements SignInIntegration
{
    private const GUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function key(): string
    {
        return 'microsoft';
    }

    public function label(): string
    {
        return 'Microsoft 365';
    }

    public function icon(): ?string
    {
        return null;
    }

    public function description(): string
    {
        return 'Let editors sign in with their Microsoft 365 account.';
    }

    public function logo(): ?string
    {
        return '/images/integrations/microsoft.svg';
    }

    public function isSetUp(Integration $integration): bool
    {
        $credentials = $integration->safeCredentials();

        return filled($credentials['client_id'] ?? null)
            && filled($credentials['client_secret'] ?? null)
            && $this->tenants($integration) !== [];
    }

    public function scopes(): array
    {
        return ['openid', 'profile', 'email', 'User.Read'];
    }

    public function socialiteConfig(Integration $integration, string $redirectUrl): array
    {
        $tenants = $this->tenants($integration);
        $credentials = $integration->safeCredentials();

        return [
            'client_id' => $credentials['client_id'] ?? null,
            'client_secret' => $credentials['client_secret'] ?? null,
            'redirect' => $redirectUrl,
            'tenant' => count($tenants) === 1 ? $tenants[0] : 'organizations',
        ];
    }

    /**
     * The tenant id (tid) must be a string and one of the configured tenants. An empty
     * allow-list rejects everyone, which also rejects the personal-account tenant.
     */
    public function passesIdentityCheck(Integration $integration, User $user): bool
    {
        $tid = $user->getRaw()['tid'] ?? null;

        return is_string($tid)
            && ! $this->isConsumerTenant($tid)
            && in_array(strtolower($tid), array_map('strtolower', $this->tenants($integration)), true);
    }

    public function identityFormComponents(): array
    {
        return [
            TagsInput::make('settings.tenants')
                ->label('Allowed tenant IDs')
                ->required(fn (Get $get): bool => (bool) $get('enabled'))
                ->helperText('Directory (tenant) IDs whose accounts may sign in.')
                ->nestedRecursiveRules([
                    'regex:'.self::GUID_PATTERN,
                    'not_in:'.Provider::MS_ENTRA_CONSUMER_TENANT_ID,
                ]),
        ];
    }

    /** @return array<int, string> */
    private function tenants(Integration $integration): array
    {
        return array_values(array_filter(
            (array) ($integration->settings['tenants'] ?? []),
            fn ($tenant) => is_string($tenant)
                && preg_match(self::GUID_PATTERN, $tenant) === 1
                && ! $this->isConsumerTenant($tenant),
        ));
    }

    /** The personal-account tenant is never an acceptable authority. */
    private function isConsumerTenant(string $tid): bool
    {
        return strtolower($tid) === Provider::MS_ENTRA_CONSUMER_TENANT_ID;
    }
}
