<?php

namespace App\Integrations\Contracts;

use App\Models\Integration;
use Laravel\Socialite\Contracts\User;

interface SignInIntegration
{
    public function key(): string;

    public function label(): string;

    public function icon(): ?string;

    /** @return array<int, string> */
    public function scopes(): array;

    /** @return array<string, mixed> */
    public function socialiteConfig(Integration $integration, string $redirectUrl): array;

    public function passesIdentityCheck(Integration $integration, User $user): bool;

    /** @return array<int, \Filament\Schemas\Components\Component> */
    public function identityFormComponents(): array;
}
