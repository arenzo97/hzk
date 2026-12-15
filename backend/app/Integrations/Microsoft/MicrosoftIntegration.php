<?php

namespace App\Integrations\Microsoft;

use App\Integrations\Contracts\MailIntegration;
use App\Integrations\Contracts\SignInIntegration;
use App\Integrations\Mail\MailConfig;
use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use App\Models\SiteSetting;
use Filament\Forms\Components\TagsInput;
use Laravel\Socialite\Contracts\User;
use SocialiteProviders\Microsoft\Provider;

class MicrosoftIntegration implements MailIntegration, SignInIntegration
{
    public const MAX_FROM_NAME_LENGTH = 100;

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
        return 'Let editors sign in, and send admin email, with Microsoft 365.';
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
            'register' => 'In the Microsoft Entra admin center (entra.microsoft.com), go to **App registrations → New registration**. Give it a name, choose **Accounts in this organizational directory only**, and register. Then open **Authentication → Add a platform → Web** and add all the redirect URIs shown below. Under **API permissions**, Microsoft Graph **User.Read** is added by default; add **openid**, **profile** and **email** (delegated). If your organisation blocks user consent, select **Grant admin consent**.',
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

    /**
     * The tenant mail is sent through: `settings.mail_tenant` when it is a valid tenant ID,
     * otherwise the only allowed sign-in tenant, otherwise none.
     */
    public function mailTenant(Integration $integration): ?string
    {
        $tenant = $integration->settings['mail_tenant'] ?? null;

        if (is_string($tenant) && $this->isAcceptableTenant($tenant)) {
            return $tenant;
        }

        $tenants = $this->tenants($integration);

        return count($tenants) === 1 ? $tenants[0] : null;
    }

    public function mailIsSetUp(Integration $integration): bool
    {
        $credentials = $integration->safeCredentials();
        $from = $integration->settings['mail_from_address'] ?? null;

        return filled($credentials['client_id'] ?? null)
            && filled($credentials['client_secret'] ?? null)
            && is_string($from)
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false
            && $this->mailTenant($integration) !== null;
    }

    public function mailIsUsable(Integration $integration): bool
    {
        return (bool) ($integration->settings['mail_enabled'] ?? false)
            && $this->mailIsSetUp($integration);
    }

    public function mailConfig(Integration $integration, bool $ignoreSwitch = false): ?MailConfig
    {
        if (! ($ignoreSwitch ? $this->mailIsSetUp($integration) : $this->mailIsUsable($integration))) {
            return null;
        }

        $credentials = $integration->safeCredentials();
        $name = $integration->settings['mail_from_name'] ?? null;

        return new MailConfig(
            integrationKey: $this->key(),
            tenantId: (string) $this->mailTenant($integration),
            clientId: (string) $credentials['client_id'],
            clientSecret: (string) $credentials['client_secret'],
            fromAddress: (string) $integration->settings['mail_from_address'],
            fromName: (is_string($name) && $name !== '' ? $name : null)
                ?? (SiteSetting::current()->site_name ?: null)
                ?? config('app.name'),
        );
    }

    public function mailSettingsErrors(array $settings): array
    {
        $errors = [];

        if (array_key_exists('mail_from_address', $settings)) {
            $from = $settings['mail_from_address'];

            if (filled($from) && (! is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false)) {
                $errors['settings.mail_from_address'] = 'Enter a valid email address.';
            }
        }

        if (array_key_exists('mail_from_name', $settings)) {
            $name = $settings['mail_from_name'];

            if ($name !== null && (! is_string($name) || mb_strlen($name) > self::MAX_FROM_NAME_LENGTH)) {
                $errors['settings.mail_from_name'] = 'The sender name may be at most '.self::MAX_FROM_NAME_LENGTH.' characters.';
            }
        }

        if (array_key_exists('mail_tenant', $settings) && filled($settings['mail_tenant'])) {
            $tenant = $settings['mail_tenant'];

            if (! is_string($tenant) || preg_match(self::GUID_PATTERN, $tenant) !== 1) {
                $errors['settings.mail_tenant'] = 'The tenant ID must be a GUID.';
            } elseif ($this->isConsumerTenant($tenant)) {
                $errors['settings.mail_tenant'] = 'The personal Microsoft account tenant is not allowed.';
            }
        }

        return $errors;
    }

    public function mailInstructions(): string
    {
        return <<<'MD'
            **1. Allow the app to send mail.** In the Microsoft Entra admin center, open your app registration → **API permissions → Add a permission → Microsoft Graph → Application permissions → Mail.Send**, then **Grant admin consent**.

            **2. Create the sender.** In the Exchange admin center, create a **shared mailbox** (no licence needed), e.g. `noreply@your-domain`.

            **3. Restrict the app to that mailbox (strongly recommended).** Without this, the app can send as *any* mailbox in your organisation. In Exchange Online PowerShell:

            ```
            Connect-ExchangeOnline
            New-ServicePrincipal -AppId <client-id> -ObjectId <enterprise-app-object-id> -DisplayName "<name>"
            New-ManagementScope -Name "<scope-name>" -RecipientRestrictionFilter "PrimarySmtpAddress -eq '<sender-address>'"
            New-ManagementRoleAssignment -App <client-id> -Role "Application Mail.Send" -CustomResourceScope "<scope-name>"
            ```

            The **object ID** is on the app's **Enterprise applications** page (not the app registration). Then go back to **API permissions** and remove the tenant-wide **Mail.Send** permission: the Exchange role assignment now grants it for that one mailbox only. Changes can take up to an hour to apply.

            **4. Test it.** Enter the sender address below, then use **Send test email**.
            MD;
    }

    /** @return array<int, string> */
    private function tenants(Integration $integration): array
    {
        return array_values(array_filter(
            (array) ($integration->settings['tenants'] ?? []),
            fn ($tenant) => is_string($tenant) && $this->isAcceptableTenant($tenant),
        ));
    }

    private function isAcceptableTenant(string $tenant): bool
    {
        return preg_match(self::GUID_PATTERN, $tenant) === 1 && ! $this->isConsumerTenant($tenant);
    }

    /** The personal-account tenant is never an acceptable authority. */
    private function isConsumerTenant(string $tid): bool
    {
        return strtolower($tid) === Provider::MS_ENTRA_CONSUMER_TENANT_ID;
    }
}
