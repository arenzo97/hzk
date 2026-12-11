<?php

namespace Tests\Feature\PageFacebookPostsTest;

use App\Integrations\Facebook\FacebookIntegration;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Page;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function turnOn(): void
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret', 'business_token' => 'business'];
    $row->enabled = true;
    $row->save();
}

function fakeGraph(array $posts): void
{
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => $posts])]);
}

function post(string $id, string $message): array
{
    return [
        'id' => $id,
        'message' => $message,
        'created_time' => '2026-12-01T10:00:00+0000',
        'permalink_url' => "https://facebook.com/$id",
    ];
}

beforeEach(function () {
    Cache::flush();
    turnOn();
});

it('exposes the chosen facebook page on the page json', function () {
    $fb = FacebookPage::factory()->create(['name' => 'Our Page', 'label' => 'Follow us', 'link' => 'https://facebook.com/our']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    $expected = ['id' => $fb->id, 'label' => 'Follow us', 'link' => 'https://facebook.com/our'];

    $this->getJson('/api/pages/news')->assertOk()->assertJsonPath('facebook_page', $expected);
    $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.facebook_page', $expected);
    expect(array_keys($this->getJson('/api/pages/news')->json('facebook_page')))->toBe(['id', 'label', 'link']);
    expect($this->getJson('/api/pages/news')->json())->not->toHaveKey('facebookPage')->not->toHaveKey('facebook_page_relation');
});

it('exposes null when there is no page, feeds are off or the page is unavailable', function () {
    Page::factory()->create(['slug' => 'plain']);
    Page::factory()->create(['slug' => 'dead', 'facebook_page_id' => FacebookPage::factory()->unavailable()->create()->id]);
    Page::factory()->create(['slug' => 'off', 'facebook_page_id' => FacebookPage::factory()->create()->id]);

    $this->getJson('/api/pages/plain')->assertOk()->assertJsonPath('facebook_page', null);
    $this->getJson('/api/pages/dead')->assertOk()->assertJsonPath('facebook_page', null);

    Integration::for(FacebookIntegration::KEY)->forceFill(['enabled' => false])->save();
    $this->getJson('/api/pages/off')->assertOk()->assertJsonPath('facebook_page', null);
});

it('never includes tokens in page json', function () {
    $fb = FacebookPage::factory()->create(['access_token' => 'tok-secret-123']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);

    expect($this->getJson('/api/pages/news')->content())->not->toContain('tok-secret-123');
    expect($this->getJson('/api/pages')->content())->not->toContain('tok-secret-123');
});

it('only exposes http and https links', function () {
    $fb = FacebookPage::factory()->create(['link' => 'javascript:alert(1)']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);

    $this->getJson('/api/pages/news')->assertJsonPath('facebook_page.link', null);

    fakeGraph([post('p1', 'Hi')]);
    $this->getJson('/api/pages/news/facebook-posts')->assertOk()->assertJsonPath('page.link', null);

    $fb->update(['link' => '//evil.test']);
    $this->getJson('/api/pages/news')->assertJsonPath('facebook_page.link', null);
});

it('returns posts for a page', function () {
    $fb = FacebookPage::factory()->create(['name' => 'Our Page', 'link' => 'https://facebook.com/our']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    fakeGraph([post('p1', 'Hello')]);

    $this->getJson('/api/pages/news/facebook-posts')
        ->assertOk()
        ->assertExactJson([
            'page' => ['label' => 'Our Page', 'link' => 'https://facebook.com/our', 'heading' => 'Latest from Our Page'],
            'posts' => [[
                'id' => 'p1',
                'message' => 'Hello',
                'created_at' => '2026-12-01T10:00:00+00:00',
                'url' => 'https://facebook.com/p1',
                'image' => null,
            ]],
        ]);
});

it('passes post text through unchanged for the frontend to escape', function () {
    $fb = FacebookPage::factory()->create();
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    fakeGraph([post('p1', '<script>alert(1)</script>')]);

    $this->getJson('/api/pages/news/facebook-posts')->assertJsonPath('posts.0.message', '<script>alert(1)</script>');
});

it('returns no posts but still the page when feeds are off or the page is unavailable', function () {
    $fb = FacebookPage::factory()->unavailable()->create(['name' => 'Dead']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    Http::fake();

    $this->getJson('/api/pages/news/facebook-posts')->assertOk()->assertJsonPath('page.label', 'Dead')->assertJsonPath('posts', []);

    $fb->update(['access_token' => 'tok']);
    Integration::for(FacebookIntegration::KEY)->forceFill(['enabled' => false])->save();
    $this->getJson('/api/pages/news/facebook-posts')->assertOk()->assertJsonPath('posts', []);
    Http::assertNothingSent();
});

it('404s posts for unpublished pages, entries and pages without a feed', function () {
    $fb = FacebookPage::factory()->create();
    Page::factory()->create(['slug' => 'draft', 'published' => false, 'facebook_page_id' => $fb->id]);
    Page::factory()->create(['slug' => 'plain']);
    Http::fake();

    $this->getJson('/api/pages/draft/facebook-posts')->assertNotFound();
    $this->getJson('/api/pages/plain/facebook-posts')->assertNotFound();
    $this->getJson('/api/pages/missing/facebook-posts')->assertNotFound();
});

it('drops posts whose url is not http(s)', function () {
    $fb = FacebookPage::factory()->create();
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    $bad = post('bad', 'Bad');
    $bad['permalink_url'] = 'javascript:alert(1)';
    fakeGraph([$bad, post('good', 'Good')]);

    $response = $this->getJson('/api/pages/news/facebook-posts')->assertOk();

    expect(array_column($response->json('posts'), 'id'))->toBe(['good']);
});

it('keeps posts but nulls images that are not http(s)', function () {
    $fb = FacebookPage::factory()->create();
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    $js = post('js', 'JS') + ['full_picture' => 'javascript:alert(1)'];
    $relative = post('rel', 'Rel') + ['full_picture' => '//evil.test/x.png'];
    fakeGraph([$js, $relative]);

    $response = $this->getJson('/api/pages/news/facebook-posts')->assertOk();

    expect(array_column($response->json('posts'), 'id'))->toBe(['js', 'rel'])
        ->and(array_column($response->json('posts'), 'image'))->toBe([null, null]);
});

it('exposes null facebook_page when the linked page token is undecryptable', function () {
    $fb = FacebookPage::factory()->create();
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id]);
    DB::table('facebook_pages')->where('id', $fb->id)->update(['access_token' => 'garbage']);

    $this->getJson('/api/pages/news')->assertOk()->assertJsonPath('facebook_page', null);
});

it('uses the page\'s own heading for the posts section when set', function () {
    $fb = FacebookPage::factory()->create(['name' => 'Our Page']);
    Page::factory()->create(['slug' => 'news', 'facebook_page_id' => $fb->id, 'facebook_heading' => 'News from our congregation']);
    Page::factory()->create(['slug' => 'blank', 'facebook_page_id' => $fb->id, 'facebook_heading' => '   ']);
    fakeGraph([post('p1', 'Hello')]);

    $this->getJson('/api/pages/news/facebook-posts')->assertJsonPath('page.heading', 'News from our congregation');
    $this->getJson('/api/pages/blank/facebook-posts')->assertJsonPath('page.heading', 'Latest from Our Page');
});
