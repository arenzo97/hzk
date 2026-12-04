<?php

namespace App\Integrations\Contracts;

use App\Models\Integration;
use Filament\Schemas\Components\Component;
use Laravel\Socialite\Contracts\User;

interface SignInIntegration
{
    public function key(): string;

    public function label(): string;

    public function icon(): ?string;

    public function description(): string;

    /** A public URL path to the logo, e.g. /images/integrations/microsoft.svg. */
    public function logo(): ?string;

    /** Whether the stored credentials and settings are complete enough to sign in with. */
    public function isSetUp(Integration $integration): bool;

    /** @return array<int, string> */
    public function scopes(): array;

    /** @return array<string, mixed> */
    public function socialiteConfig(Integration $integration, string $redirectUrl): array;

    public function passesIdentityCheck(Integration $integration, User $user): bool;

    /** @return array<int, Component> */
    public function identityFormComponents(): array;

    /**
     * Hard checks on the identity settings the form components edit, re-applied when saving so a
     * crafted payload can't bypass them. Keyed by state path, e.g. ['settings.tenants' => 'message'].
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    public function identitySettingsErrors(array $settings): array;
}
