<?php

namespace Tests\Feature\Integrations\Facebook\FacebookConnectionTest;

use App\Integrations\Facebook\FacebookConnection;
use App\Integrations\Facebook\FacebookGraph;
use App\Integrations\Facebook\FacebookGraphException;
use App\Integrations\Facebook\FacebookIntegration;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Page;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

const REDIRECT = 'https://example.test/admin/integrations/facebook/connect/callback';

function setUpApp(): void
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret'];
    $row->save();
}

function fakePages(array $pages): void
{
    // Fresh factory: earlier stubs would otherwise win over these.
    Http::swap(new Factory);
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'business-token']),
        'graph.facebook.com/*/me/accounts*' => Http::response(['data' => $pages]),
    ]);
}

function graphPage(string $id, string $name = 'Page', ?string $token = null): array
{
    return ['id' => $id, 'name' => $name, 'link' => "https://facebook.com/$id", 'access_token' => $token ?? "token-$id"];
}

it('builds the login for business dialog url', function () {
    $url = app(FacebookGraph::class)->dialogUrl('111', '222', REDIRECT, 'abc');

    $parts = parse_url($url);
    parse_str($parts['query'], $query);

    expect($parts['host'])->toBe('www.facebook.com')
        ->and($parts['path'])->toBe('/'.config('facebook.graph_version').'/dialog/oauth')
        ->and($query)->toBe([
            'client_id' => '111',
            'redirect_uri' => REDIRECT,
            'config_id' => '222',
            'state' => 'abc',
            'response_type' => 'code',
            'override_default_response_type' => 'true',
        ]);
});

it('stores the business token and creates a row per page', function () {
    setUpApp();
    fakePages([graphPage('1', 'North'), graphPage('2', 'South')]);
    $user = User::factory()->create();

    $count = app(FacebookConnection::class)->connect('code', REDIRECT, $user);

    $row = Integration::for(FacebookIntegration::KEY);
    expect($count)->toBe(2)
        ->and($row->safeCredentials()['business_token'])->toBe('business-token')
        ->and($row->safeCredentials()['app_secret'])->toBe('secret')
        ->and($row->settings['app_id'])->toBe('111')
        ->and($row->settings['connected_by'])->toBe($user->id)
        ->and($row->settings['connected_at'])->not->toBeEmpty()
        ->and(FacebookPage::count())->toBe(2);

    $north = FacebookPage::where('graph_id', '1')->first();
    expect($north->name)->toBe('North')
        ->and($north->link)->toBe('https://facebook.com/1')
        ->and($north->safeToken())->toBe('token-1');
});

it('follows paging when listing pages', function () {
    Http::fake([
        'graph.facebook.com/*/me/accounts*after=2*' => Http::response(['data' => [graphPage('3')]]),
        'graph.facebook.com/*/me/accounts*' => Http::response([
            'data' => [graphPage('1'), graphPage('2')],
            'paging' => ['next' => 'https://graph.facebook.com/v24.0/me/accounts?after=2&access_token=tok'],
        ]),
    ]);

    $pages = app(FacebookGraph::class)->pages('tok');

    expect(array_column($pages, 'graph_id'))->toBe(['1', '2', '3']);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'after=2') && str_contains($request->url(), 'access_token=tok'));
});

it('does not follow paging to another host', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response([
            'data' => [graphPage('1')],
            'paging' => ['next' => 'https://evil.test/me/accounts?after=1&access_token=tok'],
        ]),
        'evil.test/*' => Http::response(['data' => [graphPage('9')]]),
    ]);

    $pages = app(FacebookGraph::class)->pages('tok');

    expect(array_column($pages, 'graph_id'))->toBe(['1']);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.test'));
});

it('stops following paging after twenty pages', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response([
            'data' => [],
            'paging' => ['next' => 'https://graph.facebook.com/v24.0/me/accounts?after=x'],
        ]),
    ]);

    app(FacebookGraph::class)->pages('tok');

    Http::assertSentCount(20);
});

it('updates existing rows by graph id instead of duplicating', function () {
    setUpApp();
    FacebookPage::factory()->create(['graph_id' => '1', 'name' => 'Old', 'label' => 'Mine']);
    fakePages([graphPage('1', 'New')]);

    app(FacebookConnection::class)->connect('code', REDIRECT, User::factory()->create());

    $row = FacebookPage::where('graph_id', '1')->first();
    expect(FacebookPage::count())->toBe(1)
        ->and($row->name)->toBe('New')
        ->and($row->label)->toBe('Mine');
});

it('removes the token from pages the business no longer grants and restores it when they return', function () {
    setUpApp();
    $dropped = FacebookPage::factory()->create(['graph_id' => '9', 'access_token' => 'old']);
    $website = Page::factory()->create(['facebook_page_id' => $dropped->id]);
    $connection = app(FacebookConnection::class);

    fakePages([graphPage('1')]);
    $connection->connect('code', REDIRECT, User::factory()->create());

    expect($dropped->fresh()->isAvailable())->toBeFalse()
        ->and($website->fresh()->facebook_page_id)->toBe($dropped->id);

    fakePages([graphPage('1'), graphPage('9', 'Back', 'new-token')]);
    $connection->refreshPages();

    expect($dropped->fresh()->safeToken())->toBe('new-token')
        ->and($website->fresh()->facebook_page_id)->toBe($dropped->id);
});

it('throws with facebook\'s message when the code exchange fails', function () {
    setUpApp();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['error' => ['message' => 'Invalid verification code']], 400),
    ]);

    expect(fn () => app(FacebookConnection::class)->connect('bad', REDIRECT, User::factory()->create()))
        ->toThrow(FacebookGraphException::class, 'Invalid verification code');

    expect(Integration::for(FacebookIntegration::KEY)->safeCredentials())->not->toHaveKey('business_token')
        ->and(FacebookPage::count())->toBe(0);
});

it('says facebook could not be reached on connection failures', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(fn () => app(FacebookGraph::class)->pages('tok'))
        ->toThrow(FacebookGraphException::class, 'Facebook could not be reached.');
});

it('fetches raw posts with the page token', function () {
    Http::fake(['graph.facebook.com/*/55/posts*' => Http::response(['data' => [['id' => 'p1']]])]);

    $posts = app(FacebookGraph::class)->posts('55', 'page-token', 10);

    expect($posts)->toBe([['id' => 'p1']]);
    Http::assertSent(fn ($r) => $r['limit'] == 10
        && $r['fields'] === 'id,message,created_time,permalink_url,full_picture'
        && $r['access_token'] === 'page-token');
});

it('disconnects without losing website page links', function () {
    setUpApp();
    fakePages([graphPage('1')]);
    $connection = app(FacebookConnection::class);
    $connection->connect('code', REDIRECT, User::factory()->create());
    $facebook = FacebookPage::first();
    $website = Page::factory()->create(['facebook_page_id' => $facebook->id]);
    $row = Integration::for(FacebookIntegration::KEY);
    $row->enabled = true;
    $row->save();

    $connection->disconnect();

    $row = Integration::for(FacebookIntegration::KEY);
    expect($row->safeCredentials())->not->toHaveKey('business_token')
        ->and($row->safeCredentials()['app_secret'])->toBe('secret')
        ->and($row->settings)->not->toHaveKey('connected_at')
        ->and($row->settings['app_id'])->toBe('111')
        ->and($row->enabled)->toBeFalse()
        ->and(FacebookPage::count())->toBe(1)
        ->and($facebook->fresh()->isAvailable())->toBeFalse()
        ->and($website->fresh()->facebook_page_id)->toBe($facebook->id);
});

it('refuses to refresh when not connected', function () {
    setUpApp();

    expect(fn () => app(FacebookConnection::class)->refreshPages())
        ->toThrow(FacebookGraphException::class);
});
