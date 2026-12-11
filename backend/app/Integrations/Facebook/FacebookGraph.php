<?php

namespace App\Integrations\Facebook;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class FacebookGraph
{
    private const MAX_PAGES = 20;

    private const POST_FIELDS = 'id,message,created_time,permalink_url,full_picture';

    public function dialogUrl(string $appId, string $configId, string $redirectUri, string $state): string
    {
        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => $appId,
            'redirect_uri' => $redirectUri,
            'config_id' => $configId,
            'state' => $state,
            'response_type' => 'code',
            'override_default_response_type' => 'true',
        ]);
    }

    public function exchangeCode(string $appId, string $appSecret, string $redirectUri, string $code): string
    {
        $response = $this->get('oauth/access_token', [
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new FacebookGraphException('Facebook did not return an access token.');
        }

        return $token;
    }

    /**
     * @return array<int, array{graph_id: string, name: string, link: ?string, access_token: string}>
     */
    public function pages(string $token): array
    {
        $pages = [];
        $response = $this->get('me/accounts', [
            'fields' => 'id,name,link,access_token',
            'limit' => 100,
            'access_token' => $token,
        ]);

        for ($requests = 1; ; $requests++) {
            foreach ((array) $response->json('data', []) as $page) {
                if (! filled($page['id'] ?? null) || ! filled($page['access_token'] ?? null)) {
                    continue;
                }

                $pages[] = [
                    'graph_id' => (string) $page['id'],
                    'name' => (string) ($page['name'] ?? $page['id']),
                    'link' => $page['link'] ?? null,
                    'access_token' => $page['access_token'],
                ];
            }

            $next = $response->json('paging.next');

            // The next link carries the token, so it is only followed on Facebook itself.
            if (! is_string($next) || parse_url($next, PHP_URL_HOST) !== 'graph.facebook.com' || $requests >= self::MAX_PAGES) {
                return $pages;
            }

            $response = $this->send(fn (PendingRequest $http) => $http->get($next));
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function posts(string $graphId, string $pageToken, int $limit): array
    {
        return (array) $this->get($graphId.'/posts', [
            'fields' => self::POST_FIELDS,
            'limit' => $limit,
            'access_token' => $pageToken,
        ])->json('data', []);
    }

    private function version(): string
    {
        return config('facebook.graph_version');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function get(string $path, array $query): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->get(
            'https://graph.facebook.com/'.$this->version().'/'.$path,
            $query,
        ));
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     */
    private function send(callable $request): Response
    {
        try {
            $response = $request(Http::timeout(config('facebook.timeout_seconds')));
        } catch (ConnectionException) {
            // Not rethrown with the cause: connection errors can echo the request URL, which carries tokens.
            throw new FacebookGraphException('Facebook could not be reached.');
        }

        if ($response->failed()) {
            $message = $response->json('error.message');

            throw new FacebookGraphException(is_string($message) && $message !== '' ? $message : 'Facebook could not be reached.');
        }

        return $response;
    }
}
