<?php

namespace App\Http\Controllers\Integrations;

use App\Filament\Pages\FacebookSettings;
use App\Http\Controllers\Controller;
use App\Integrations\Facebook\FacebookConnection;
use App\Integrations\Facebook\FacebookGraph;
use App\Integrations\Facebook\FacebookGraphException;
use App\Integrations\Facebook\FacebookIntegration;
use App\Policies\UserPolicy;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;

/**
 * The Facebook Login for Business flow behind the "Connect" button on the settings page.
 * Fixed paths with no {provider}, so the sign-in integration middleware leaves them alone.
 */
class FacebookConnectController extends Controller
{
    private const STATE_KEY = 'facebook_oauth_state';

    public function __construct(
        private FacebookIntegration $integration,
        private FacebookGraph $graph,
        private FacebookConnection $connection,
    ) {}

    public function redirect(): RedirectResponse
    {
        $this->authorizeSuperAdmin();

        $row = $this->integration->stored();
        abort_unless($this->integration->appIsSetUp($row), 404);

        $state = Str::random(40);
        session()->put(self::STATE_KEY, $state);

        return redirect()->away($this->graph->dialogUrl(
            (string) $row->settings['app_id'],
            (string) $row->settings['config_id'],
            $this->redirectUri(),
            $state,
        ));
    }

    public function callback(): RedirectResponse
    {
        $this->authorizeSuperAdmin();

        // Pulled so a state works once; a replayed or forged callback never reaches Facebook.
        $expected = (string) session()->pull(self::STATE_KEY, '');
        $state = request()->query('state');
        $code = request()->query('code');

        if ($expected === '' || ! is_string($state) || ! hash_equals($expected, $state)
            || filled(request()->query('error')) || ! is_string($code) || $code === '') {
            return $this->back('Facebook connection was cancelled or expired. Try again.', 'danger');
        }

        try {
            $count = $this->connection->connect($code, $this->redirectUri(), Filament::auth()->user());
        } catch (FacebookGraphException $e) {
            return $this->back($e->getMessage(), 'danger');
        }

        return $this->back('Connected '.$count.' Facebook '.Str::plural('Page', $count).'.', 'success');
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(UserPolicy::isSuperAdmin(Filament::auth()->user()), 403);
    }

    private function redirectUri(): string
    {
        return route('filament.admin.integrations.facebook.callback');
    }

    // One place to point at the settings page.
    private function settingsUrl(): string
    {
        return FacebookSettings::getUrl();
    }

    private function back(string $title, string $status): RedirectResponse
    {
        Notification::make()->title($title)->status($status)->send();

        return redirect()->to($this->settingsUrl());
    }
}
