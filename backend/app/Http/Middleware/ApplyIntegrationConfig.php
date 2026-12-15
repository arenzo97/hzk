<?php

namespace App\Http\Middleware;

use App\Integrations\IntegrationRegistry;
use App\Models\Integration;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns the stored sign-in integrations into Socialite config at runtime, and hides
 * the OAuth routes of any provider that isn't enabled.
 */
class ApplyIntegrationConfig
{
    public function __construct(private IntegrationRegistry $registry) {}

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = [];

        foreach ($this->registry->signIn() as $key => $provider) {
            // Unreadable credentials (rotated APP_KEY) leave the provider off rather than breaking the panel.
            if (! $this->registry->usable($key)) {
                continue;
            }

            $integration = Integration::for($key);

            $enabled[] = $key;

            config(["services.$key" => $provider->socialiteConfig(
                $integration,
                route('socialite.filament.'.(Filament::getCurrentPanel()?->getId() ?? 'admin').'.oauth.callback', ['provider' => $key]),
            )]);
        }

        $requested = $request->route('provider');

        if ($requested !== null && ! in_array($requested, $enabled, true)) {
            abort(404);
        }

        return $next($request);
    }
}
