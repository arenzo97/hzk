<?php

namespace Tests\Feature\Integrations\Facebook\FacebookPostsTest;

use App\Integrations\Facebook\FacebookIntegration;
use App\Integrations\Facebook\FacebookPosts;
use App\Models\FacebookPage;
use App\Models\Integration;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function turnOn(): void
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret', 'business_token' => 'business'];
    $row->enabled = true;
    $row->save();
}

function graphPosts(int $count = 10): array
{
    $posts = [];
    for ($i = 1; $i <= $count; $i++) {
        $posts[] = [
            'id' => "p$i",
            'message' => "Post $i",
            'created_time' => '2026-12-01T10:00:00+0000',
            'permalink_url' => "https://facebook.com/p$i",
            'full_picture' => "https://img.test/$i.jpg",
        ];
    }

    return $posts;
}

function fakeGraph(array $posts): void
{
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => $posts])]);
}

beforeEach(function () {
    Cache::flush();
    turnOn();
});

it('returns normalised posts newest first, at most six', function () {
    $posts = graphPosts();
    unset($posts[1]['message'], $posts[1]['full_picture']);
    fakeGraph($posts);
    $page = FacebookPage::factory()->create();

    $result = app(FacebookPosts::class)->for($page);

    expect($result)->toHaveCount(6)
        ->and(array_column($result, 'id'))->toBe(['p1', 'p3', 'p4', 'p5', 'p6', 'p7'])
        ->and($result[0])->toBe([
            'id' => 'p1',
            'message' => 'Post 1',
            'created_at' => '2026-12-01T10:00:00+00:00',
            'url' => 'https://facebook.com/p1',
            'image' => 'https://img.test/1.jpg',
        ]);
});

it('caches for ten minutes', function () {
    fakeGraph(graphPosts(2));
    $page = FacebookPage::factory()->create();

    app(FacebookPosts::class)->for($page);
    app(FacebookPosts::class)->for($page);
    Http::assertSentCount(1);

    $this->travel(11)->minutes();
    app(FacebookPosts::class)->for($page);
    Http::assertSentCount(2);
});

it('serves the last good posts when facebook fails', function () {
    fakeGraph(graphPosts(2));
    $page = FacebookPage::factory()->create();
    $good = app(FacebookPosts::class)->for($page);

    $this->travel(11)->minutes();
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);

    expect(app(FacebookPosts::class)->for($page))->toBe($good)
        ->and($page->fresh()->last_error)->not->toBeNull();
});

it('caches failures so a dead facebook is asked once per ten minutes', function () {
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::failedConnection()]);
    $page = FacebookPage::factory()->create();

    expect(app(FacebookPosts::class)->for($page))->toBe([])
        ->and(app(FacebookPosts::class)->for($page))->toBe([]);
    Http::assertSentCount(1);
});

it('records success', function () {
    fakeGraph(graphPosts(2));
    $page = FacebookPage::factory()->create(['last_error' => 'old']);

    app(FacebookPosts::class)->for($page);

    $page->refresh();
    expect($page->last_fetched_at)->not->toBeNull()->and($page->last_error)->toBeNull();
});

it('returns nothing when feeds are off, the page has no token, or the token is unreadable', function () {
    fakeGraph(graphPosts(2));

    $page = FacebookPage::factory()->create();
    $noToken = FacebookPage::factory()->create(['access_token' => null]);
    $broken = FacebookPage::factory()->create();
    FacebookPage::whereKey($broken->id)->update(['access_token' => 'not-encrypted']);

    expect(app(FacebookPosts::class)->for($noToken))->toBe([])
        ->and(app(FacebookPosts::class)->for($broken->fresh()))->toBe([]);

    Integration::for(FacebookIntegration::KEY)->forceFill(['enabled' => false])->save();
    expect(app(FacebookPosts::class)->for($page))->toBe([]);

    Http::assertNothingSent();
});

it('asks graph for ten posts', function () {
    fakeGraph(graphPosts(2));

    app(FacebookPosts::class)->for(FacebookPage::factory()->create());

    Http::assertSent(fn ($request) => $request['limit'] == 10);
});

it('skips posts without an id or permalink', function () {
    $posts = graphPosts(4);
    unset($posts[0]['id'], $posts[1]['permalink_url']);
    fakeGraph($posts);

    $result = app(FacebookPosts::class)->for(FacebookPage::factory()->create());

    expect(array_column($result, 'id'))->toBe(['p3', 'p4']);
});

it('skips posts with a missing or unparseable created time without throwing', function () {
    $posts = graphPosts(4);
    $posts[0]['created_time'] = 'not a date';
    unset($posts[1]['created_time']);
    fakeGraph($posts);

    $result = app(FacebookPosts::class)->for(FacebookPage::factory()->create());

    expect(array_column($result, 'id'))->toBe(['p3', 'p4']);
});

it('uses null for a missing or empty message and a missing image', function () {
    $posts = graphPosts(3);
    unset($posts[0]['message']);
    $posts[1]['message'] = '';
    unset($posts[2]['full_picture']);
    fakeGraph($posts);

    $result = app(FacebookPosts::class)->for(FacebookPage::factory()->create());

    expect($result[0]['message'])->toBeNull()->and($result[0]['image'])->toBe('https://img.test/1.jpg')
        ->and($result[1]['message'])->toBeNull()->and($result[1]['image'])->toBe('https://img.test/2.jpg')
        ->and($result[2]['message'])->toBe('Post 3')->and($result[2]['image'])->toBeNull();
});

it('treats wrongly typed graph fields as missing instead of throwing', function () {
    $posts = graphPosts(5);
    $posts[0]['permalink_url'] = ['x'];
    $posts[1]['id'] = ['x'];
    $posts[2]['created_time'] = ['x'];
    $posts[3]['message'] = ['x'];
    $posts[4]['full_picture'] = ['x'];
    fakeGraph($posts);

    $result = app(FacebookPosts::class)->for(FacebookPage::factory()->create());

    expect(array_column($result, 'id'))->toBe(['p4', 'p5'])
        ->and($result[0]['message'])->toBeNull()
        ->and($result[1]['image'])->toBeNull();
});
