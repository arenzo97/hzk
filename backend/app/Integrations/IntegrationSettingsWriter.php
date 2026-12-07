<?php

namespace App\Integrations;

use App\Integrations\SignIn\SignInForm;
use App\Models\Integration;
use App\Support\RoleCapabilities;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;

/**
 * The one place integration settings are saved, by the setup wizard and the edit modals alike.
 *
 * Merges a partial payload over the stored values and re-validates the merged result, so
 * cross-section rules hold and a crafted payload can't bypass the form's rules. Atomic: when
 * validation fails nothing is written.
 */
class IntegrationSettingsWriter
{
    public function __construct(private IntegrationRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $data  any subset of `enabled`, `credentials.*` and `settings.*`, nested or dotted
     *
     * @throws ValidationException
     */
    public function save(string $key, array $data): Integration
    {
        $definition = $this->registry->signInFor($key)
            ?? throw new InvalidArgumentException("Unknown integration [{$key}].");

        $data = Arr::undot($data);
        $integration = Integration::for($key);

        // Switching off is the kill switch: it must work even when stored values have become
        // invalid (e.g. the default role was deleted), so only `enabled` is written.
        if (array_keys($data) === ['enabled'] && ! $data['enabled']) {
            if ($integration->exists) {
                $integration->newQuery()->whereKey($integration->getKey())->update(['enabled' => false]);
                $integration->setRawAttributes(['enabled' => false] + $integration->getAttributes(), true);
            } else {
                $integration->fill(['enabled' => false])->save();
            }

            return $integration;
        }

        // Email's kill switch, for the same reason: only `settings.mail_enabled` is written.
        if ($this->isMailSwitchOff($data)) {
            $settings = array_replace($integration->settings ?? [], ['mail_enabled' => false]);

            if ($integration->exists) {
                $integration->newQuery()->whereKey($integration->getKey())->update(['settings' => json_encode($settings)]);
                $integration->setRawAttributes(['settings' => json_encode($settings)] + $integration->getAttributes(), true);
            }

            return $integration;
        }

        $storedCredentials = $integration->safeCredentials();

        // Unreadable stored credentials (rotated APP_KEY): forget them, or Eloquent's dirty
        // check would try to decrypt them while saving the new ones.
        if ($storedCredentials === [] && $integration->exists) {
            $integration->setRawAttributes(['credentials' => null] + $integration->getAttributes(), true);
        }

        $credentialsInput = (array) ($data['credentials'] ?? []);
        $credentials = array_replace($storedCredentials, $credentialsInput);
        $secret = $credentialsInput['client_secret'] ?? null;
        $credentials['client_secret'] = filled($secret) ? $secret : ($storedCredentials['client_secret'] ?? null);

        $settingsInput = $this->trimMailSettings((array) ($data['settings'] ?? []));
        $settings = array_replace($integration->settings ?? [], $settingsInput);
        $mail = $this->registry->mailFor($key);

        $errors = [
            ...$definition->identitySettingsErrors($settings),
            ...$this->domainFormatErrors($settingsInput),
            ...$this->defaultRoleErrors($settings),
            ...($mail?->mailSettingsErrors($settingsInput) ?? []),
        ];

        if (array_key_exists('domains', $settings)) {
            $settings['domains'] = SignInForm::normaliseDomains((array) $settings['domains']);
        }

        if (! isset($errors['settings.domains']) && $this->domainsMissing($settings)) {
            $errors['settings.domains'] = 'Add at least one email domain: new users get a role that can edit content.';
        }

        $integration->fill([
            'enabled' => (bool) ($data['enabled'] ?? $integration->enabled),
            'credentials' => $credentials,
            'settings' => $settings,
        ]);

        if ($integration->enabled && ! $definition->isSetUp($integration)) {
            $errors['enabled'] = 'Finish setting up '.$definition->label().' before turning it on.';
        }

        if ($mail !== null && ($settings['mail_enabled'] ?? false) && ! $mail->mailIsSetUp($integration)) {
            $errors['settings.mail_enabled'] = 'Finish setting up email before turning it on.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $integration->save();

        return $integration;
    }

    /**
     * Checks only the domains in this payload; stored ones were checked when they were saved.
     *
     * @param  array<string, mixed>  $settingsInput
     * @return array<string, string>
     */
    private function domainFormatErrors(array $settingsInput): array
    {
        if (! array_key_exists('domains', $settingsInput)) {
            return [];
        }

        $domains = $settingsInput['domains'] ?? [];

        if (! is_array($domains)) {
            return ['settings.domains' => 'The email domains must be a list.'];
        }

        foreach ($domains as $domain) {
            if (! is_string($domain) || preg_match(SignInForm::DOMAIN_PATTERN, trim($domain)) !== 1) {
                return ['settings.domains' => 'Each entry must be an email domain, e.g. example.com.'];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    private function defaultRoleErrors(array $settings): array
    {
        $roleId = $settings['default_role_id'] ?? null;

        if (blank($roleId)) {
            return [];
        }

        $role = is_numeric($roleId) ? Role::find((int) $roleId) : null;

        return $role === null || $role->name === config('filament-shield.super_admin.name')
            ? ['settings.default_role_id' => 'Choose an existing role other than super admin.']
            : [];
    }

    /** @param array<string, mixed> $data */
    private function isMailSwitchOff(array $data): bool
    {
        return array_keys($data) === ['settings']
            && is_array($data['settings'])
            && array_keys($data['settings']) === ['mail_enabled']
            && ! $data['settings']['mail_enabled'];
    }

    /**
     * Trims the sender fields; a blank value is stored as null.
     *
     * @param  array<string, mixed>  $settingsInput
     * @return array<string, mixed>
     */
    private function trimMailSettings(array $settingsInput): array
    {
        foreach (['mail_from_address', 'mail_from_name', 'mail_tenant'] as $field) {
            if (is_string($settingsInput[$field] ?? null)) {
                $settingsInput[$field] = trim($settingsInput[$field]) === '' ? null : trim($settingsInput[$field]);
            }
        }

        if (array_key_exists('mail_enabled', $settingsInput)) {
            $settingsInput['mail_enabled'] = (bool) $settingsInput['mail_enabled'];
        }

        return $settingsInput;
    }

    /** @param array<string, mixed> $settings */
    private function domainsMissing(array $settings): bool
    {
        $roleId = $settings['default_role_id'] ?? null;

        return (bool) ($settings['auto_register'] ?? false)
            && is_numeric($roleId)
            && RoleCapabilities::canEdit(Role::find((int) $roleId))
            && SignInForm::normaliseDomains((array) ($settings['domains'] ?? [])) === [];
    }
}
