<?php

namespace App\Integrations\SignIn;

use App\Models\Integration;
use Spatie\Permission\Models\Role;

readonly class SignInSettings
{
    /** @param array<int, string> $domains */
    public function __construct(
        public array $domains,
        public bool $autoRegister,
        public ?int $defaultRoleId,
    ) {}

    public static function fromIntegration(Integration $integration): self
    {
        $settings = $integration->settings ?? [];

        $domains = collect($settings['domains'] ?? [])
            ->filter(fn ($d) => is_string($d))
            ->map(fn (string $domain) => strtolower(ltrim(trim($domain), '@')))
            ->filter()
            ->values()
            ->all();

        return new self(
            domains: $domains,
            autoRegister: (bool) ($settings['auto_register'] ?? false),
            defaultRoleId: isset($settings['default_role_id']) ? (int) $settings['default_role_id'] : null,
        );
    }

    public function allowsEmail(?string $email): bool
    {
        if ($this->domains === []) {
            return true;
        }

        if (! $email || ! str_contains($email, '@')) {
            return false;
        }

        return in_array(strtolower(substr(strrchr($email, '@'), 1)), $this->domains, true);
    }

    public function defaultRole(): ?Role
    {
        if ($this->defaultRoleId === null) {
            return null;
        }

        $role = Role::find($this->defaultRoleId);

        return $role && $role->name !== config('filament-shield.super_admin.name') ? $role : null;
    }
}
