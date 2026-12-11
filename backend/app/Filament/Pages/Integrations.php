<?php

namespace App\Filament\Pages;

use App\Integrations\Facebook\FacebookIntegration;
use App\Integrations\IntegrationRegistry;
use App\Integrations\IntegrationStatus;
use App\Models\Integration;
use App\Models\User;
use App\Policies\UserPolicy;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Super admin only: a grid of the external services that can be connected (today Microsoft 365 sign-in and email).
 */
class Integrations extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Integrations';

    protected static ?string $title = 'Integrations';

    protected static ?string $slug = 'integrations';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.integrations';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return array<int, array<string, mixed>> */
    public function getCards(): array
    {
        $cards = [];

        foreach (app(IntegrationRegistry::class)->signIn() as $key => $definition) {
            $integration = Integration::for($key);
            $status = IntegrationStatus::for($integration, $definition);

            $cards[] = [
                'key' => $key,
                'label' => $definition->label(),
                'description' => $definition->description(),
                'logo' => $definition->logo(),
                'icon' => $definition->icon() ?? 'heroicon-o-puzzle-piece',
                'capabilities' => $this->capabilities($key, $integration, $status),
                'status' => $status,
                'statusColor' => match ($status) {
                    IntegrationStatus::On => 'success',
                    IntegrationStatus::Off => 'gray',
                    IntegrationStatus::NotSetUp => 'warning',
                },
                'expiresSoon' => $integration->secretExpiresSoon(),
                'url' => $status === IntegrationStatus::NotSetUp
                    ? IntegrationSetup::getUrl(['integration' => $key])
                    : IntegrationView::getUrl(['integration' => $key]),
            ];
        }

        return [...$cards, $this->facebookCard()];
    }

    /** @return array<string, mixed> */
    private function facebookCard(): array
    {
        $facebook = app(FacebookIntegration::class);
        $status = $facebook->status($facebook->stored());

        return [
            'key' => FacebookIntegration::KEY,
            'label' => $facebook->label(),
            'description' => $facebook->description(),
            'logo' => $facebook->logo(),
            'icon' => $facebook->icon(),
            'capabilities' => [['label' => 'Posts', 'on' => $status === IntegrationStatus::On]],
            'status' => $status,
            'statusColor' => match ($status) {
                IntegrationStatus::On => 'success',
                IntegrationStatus::Off => 'gray',
                IntegrationStatus::NotSetUp => 'warning',
            },
            'expiresSoon' => false,
            'url' => FacebookSettings::getUrl(),
        ];
    }

    /**
     * What the integration can do, each marked on or off.
     *
     * @return array<int, array{label: string, on: bool}>
     */
    private function capabilities(string $key, Integration $integration, IntegrationStatus $status): array
    {
        $capabilities = [['label' => 'Sign-in', 'on' => $status === IntegrationStatus::On]];

        $mail = app(IntegrationRegistry::class)->mailFor($key);

        if ($mail !== null) {
            $capabilities[] = ['label' => 'Email', 'on' => $mail->mailIsUsable($integration)];
        }

        return $capabilities;
    }
}
