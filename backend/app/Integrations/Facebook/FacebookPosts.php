<?php

namespace App\Integrations\Facebook;

use App\Models\FacebookPage;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final class FacebookPosts
{
    // Over-fetch so dropped posts (no text and no image) don't leave us short.
    private const FETCH_LIMIT = 10;

    public function __construct(
        private readonly FacebookGraph $graph,
        private readonly FacebookIntegration $integration,
    ) {}

    /**
     * Never throws: this runs during page render.
     *
     * @return array<int, array{id: string, message: ?string, created_at: string, url: string, image: ?string}>
     */
    public function for(FacebookPage $page): array
    {
        $token = $page->safeToken();

        if ($token === null || ! $this->integration->isOn()) {
            return [];
        }

        $key = "facebook:posts:{$page->id}";
        $lastGoodKey = "$key:last-good";

        return Cache::remember($key, now()->addMinutes(config('facebook.cache_minutes')), function () use ($page, $token, $lastGoodKey) {
            try {
                $posts = $this->normalise($this->graph->posts($page->graph_id, $token, self::FETCH_LIMIT));
            } catch (FacebookGraphException $e) {
                $page->recordError($e->getMessage());

                // Cached for the fresh window so a dead Facebook is asked once per window.
                return Cache::get($lastGoodKey, []);
            }

            Cache::forever($lastGoodKey, $posts);
            $page->recordSuccess();

            return $posts;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @return array<int, array{id: string, message: ?string, created_at: string, url: string, image: ?string}>
     */
    private function normalise(array $raw): array
    {
        $posts = [];

        foreach ($raw as $post) {
            if (blank($post['id'] ?? null) || blank($post['permalink_url'] ?? null)) {
                continue;
            }

            $message = filled($post['message'] ?? null) ? $post['message'] : null;
            $image = filled($post['full_picture'] ?? null) ? $post['full_picture'] : null;

            if ($message === null && $image === null) {
                continue;
            }

            // Carbon::parse('') silently means "now", so reject a missing value first.
            try {
                $createdAt = blank($post['created_time'] ?? null)
                    ? throw new InvalidFormatException('missing created_time')
                    : Carbon::parse($post['created_time'])->toIso8601String();
            } catch (InvalidFormatException) {
                continue;
            }

            $posts[] = [
                'id' => (string) $post['id'],
                'message' => $message,
                'created_at' => $createdAt,
                'url' => $post['permalink_url'],
                'image' => $image,
            ];
        }

        return array_slice($posts, 0, (int) config('facebook.posts_limit'));
    }
}
