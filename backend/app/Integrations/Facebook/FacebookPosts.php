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
            // Graph is trusted for shape only loosely: a non-string field counts as missing.
            $id = self::text($post['id'] ?? null);
            $url = self::text($post['permalink_url'] ?? null);
            $createdTime = self::text($post['created_time'] ?? null);

            if ($id === null || $url === null || $createdTime === null) {
                continue;
            }

            $message = self::text($post['message'] ?? null);
            $image = self::text($post['full_picture'] ?? null);

            if ($message === null && $image === null) {
                continue;
            }

            try {
                $createdAt = Carbon::parse($createdTime)->toIso8601String();
            } catch (InvalidFormatException) {
                continue;
            }

            $posts[] = [
                'id' => $id,
                'message' => $message,
                'created_at' => $createdAt,
                'url' => $url,
                'image' => $image,
            ];
        }

        return array_slice($posts, 0, (int) config('facebook.posts_limit'));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
