<?php

namespace App\Integrations\Microsoft;

use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use Filament\Forms\Components\TagsInput;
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

    public function instructions(): array
    {
        return [
            'register' => 'In the Microsoft Entra admin center (entra.microsoft.com), go to **App registrations → New registration**. Give it a name, choose **Accounts in this organizational directory only**, and register. Then open **Authentication → Add a platform → Web** and add both redirect URIs shown below. Under **API permissions**, Microsoft Graph **User.Read** is added by default; add **openid**, **profile** and **email** (delegated). If your organisation blocks user consent, select **Grant admin consent**.',
            'connection' => 'Open your app registration in the Microsoft Entra admin center. The **Application (client) ID** is on the **Overview** page. For the secret, go to **Certificates & secrets → New client secret** and copy the **Value** (not the Secret ID). It is shown only once. Secrets last at most 24 months; the **Expires** column shows the date.',
            'access' => 'The **Directory (tenant) ID** is on your app registration\'s **Overview** page. Email domains are your organisation\'s verified domains, listed under **Domain names** in the Microsoft Entra admin center.',
        ];
    }

    public function fieldHints(): array
    {
        return [
            'credentials.client_id' => 'Overview → Application (client) ID',
            'credentials.client_secret' => 'Certificates & secrets → the secret\'s Value (shown once)',
            'credentials.secret_expires_at' => 'Certificates & secrets → Expires',
            'settings.tenants' => 'Overview → Directory (tenant) ID',
            'settings.domains' => 'Verified domains, e.g. example.org',
        ];
    }

    public function accessSummary(Integration $integration): string
    {
        $count = count($this->tenants($integration));
        $domains = SignInForm::normaliseDomains((array) ($integration->settings['domains'] ?? []));

        return $count.' '.str('tenant')->plural($count).' · domains: '.($domains === [] ? 'any' : implode(', ', $domains));
    }

    public function identityFormComponents(): array
    {
        return [
            TagsInput::make('settings.tenants')
                ->label('Allowed tenant IDs')
                ->required()
                ->helperText(trim('Directory (tenant) IDs whose accounts may sign in. '.($this->fieldHints()['settings.tenants'] ?? '')))
                ->nestedRecursiveRules([
                    'regex:'.self::GUID_PATTERN,
                    'not_in:'.Provider::MS_ENTRA_CONSUMER_TENANT_ID,
                ]),
        ];
    }

    public function identitySettingsErrors(array $settings): array
    {
        $tenants = $settings['tenants'] ?? [];

        if (! is_array($tenants)) {
            return ['settings.tenants' => 'The tenant IDs must be a list.'];
        }

        foreach ($tenants as $tenant) {
            if (! is_string($tenant) || preg_match(self::GUID_PATTERN, $tenant) !== 1) {
                return ['settings.tenants' => 'Each tenant ID must be a GUID.'];
            }

            if ($this->isConsumerTenant($tenant)) {
                return ['settings.tenants' => 'The personal Microsoft account tenant is not allowed.'];
            }
        }

        return [];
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
