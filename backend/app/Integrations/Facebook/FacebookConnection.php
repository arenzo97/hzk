<?php

namespace App\Integrations\Facebook;

use App\Models\FacebookPage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class FacebookConnection
{
    public function __construct(
        private readonly FacebookGraph $graph,
        private readonly FacebookIntegration $integration,
    ) {}

    /**
     * Exchanges the OAuth code for the business token, stores it and syncs the Pages.
     * The redirect URI is passed in because Facebook requires the exact one used for the dialog.
     *
     * @return int number of available Pages
     */
    public function connect(string $code, string $redirectUri, User $by): int
    {
        $row = $this->integration->stored();
        $credentials = $row->safeCredentials();

        $token = $this->graph->exchangeCode(
            (string) ($row->settings['app_id'] ?? ''),
            (string) ($credentials['app_secret'] ?? ''),
            $redirectUri,
            $code,
        );

        $pages = $this->graph->pages($token);

        $row->fill([
            'credentials' => [...$credentials, 'business_token' => $token],
            'settings' => [
                ...($row->settings ?? []),
                'connected_at' => now()->toIso8601String(),
                'connected_by' => $by->id,
            ],
        ])->save();

        return $this->sync($pages);
    }

    /**
     * @return int number of available Pages
     */
    public function refreshPages(): int
    {
        $token = $this->integration->stored()->safeCredentials()['business_token'] ?? null;

        if (! filled($token)) {
            throw new FacebookGraphException('Facebook is not connected.');
        }

        return $this->sync($this->graph->pages($token));
    }

    /**
     * Rows stay so website pages keep their link across a reconnect.
     */
    public function disconnect(): void
    {
        DB::transaction(function () {
            $row = $this->integration->stored();
            $credentials = $row->safeCredentials();
            $settings = $row->settings ?? [];

            unset($credentials['business_token'], $settings['connected_at'], $settings['connected_by']);

            $row->fill([
                'enabled' => false,
                'credentials' => $credentials,
                'settings' => $settings,
            ])->save();

            FacebookPage::query()->update(['access_token' => null]);
        });
    }

    /**
     * @param  array<int, array{graph_id: string, name: string, link: ?string, access_token: string}>  $pages
     */
    private function sync(array $pages): int
    {
        DB::transaction(function () use ($pages) {
            foreach ($pages as $page) {
                FacebookPage::updateOrCreate(
                    ['graph_id' => $page['graph_id']],
                    ['name' => $page['name'], 'link' => $page['link'], 'access_token' => $page['access_token']],
                );
            }

            // Pages the business no longer grants lose their token but keep their row and links.
            $returned = array_column($pages, 'graph_id');
            FacebookPage::query()->whereNotIn('graph_id', $returned)->update(['access_token' => null]);
        });

        return count($pages);
    }
}
