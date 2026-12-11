<?php

namespace Tests\Feature\Integrations\Facebook\FacebookConnectTest;

use App\Integrations\Facebook\FacebookIntegration;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

const SETTINGS_URL = '/integrations/facebook/settings';

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(config('filament-shield.super_admin.name')));
    test()->actingAs($user);

    return $user;
}

function setUpApp(): void
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret'];
    $row->save();
}

function fakeGraph(int $pages = 3): void
{
    $data = [];
    for ($i = 1; $i <= $pages; $i++) {
        $data[] = ['id' => "p$i", 'name' => "Page $i", 'link' => "https://facebook.com/p$i", 'access_token' => "t$i"];
    }

    Http::swap(new Factory);
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'business-token']),
        'graph.facebook.com/*/me/accounts*' => Http::response(['data' => $data]),
    ]);
}

function startConnect(): string
{
    test()->get('/integrations/facebook/connect')->assertRedirect();

    return session('facebook_oauth_state');
}

it('only lets super admins connect', function () {
    setUpApp();
    $this->actingAs(User::factory()->create());

    $this->get('/integrations/facebook/connect')->assertForbidden();
    $this->get('/integrations/facebook/connect/callback?code=c&state=s')->assertForbidden();
});

it('404s connect until the meta app is saved', function () {
    actAsSuperAdmin();

    $this->get('/integrations/facebook/connect')->assertNotFound();
});

it('redirects to the facebook dialog with a fresh state', function () {
    setUpApp();
    actAsSuperAdmin();

    $response = $this->get('/integrations/facebook/connect');

    $state = session('facebook_oauth_state');
    $location = $response->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);

    expect($state)->not->toBeEmpty()
        ->and($location)->toStartWith('https://www.facebook.com/')
        ->and($query['state'])->toBe($state)
        ->and($query['client_id'])->toBe('111')
        ->and($query['config_id'])->toBe('222')
        ->and($query['redirect_uri'])->toBe(route('filament.admin.integrations.facebook.callback'));
});

it('connects and returns to the settings page with a success notification', function () {
    setUpApp();
    fakeGraph(3);
    actAsSuperAdmin();
    $state = startConnect();

    $this->get('/integrations/facebook/connect/callback?code=abc&state='.$state)
        ->assertRedirect(url(SETTINGS_URL));

    Notification::assertNotified('Connected 3 Facebook Pages.');
    expect(FacebookPage::count())->toBe(3)
        ->and(Integration::for(FacebookIntegration::KEY)->safeCredentials()['business_token'])->toBe('business-token');
});

it('uses the singular for one page', function () {
    setUpApp();
    fakeGraph(1);
    actAsSuperAdmin();
    $state = startConnect();

    $this->get('/integrations/facebook/connect/callback?code=abc&state='.$state);

    Notification::assertNotified('Connected 1 Facebook Page.');
});

it('rejects a missing or mismatched state and stores nothing', function () {
    setUpApp();
    fakeGraph();
    actAsSuperAdmin();

    $this->get('/integrations/facebook/connect/callback?code=abc')->assertRedirect(url(SETTINGS_URL));
    startConnect();
    $this->get('/integrations/facebook/connect/callback?code=abc&state=wrong')->assertRedirect(url(SETTINGS_URL));

    Notification::assertNotified('Facebook connection was cancelled or expired. Try again.');
    Http::assertNothingSent();
    expect(FacebookPage::count())->toBe(0)
        ->and(Integration::for(FacebookIntegration::KEY)->safeCredentials())->not->toHaveKey('business_token');
});

it('makes the state single use', function () {
    setUpApp();
    fakeGraph();
    actAsSuperAdmin();
    $state = startConnect();

    $this->get('/integrations/facebook/connect/callback?code=abc&state='.$state);
    Http::swap(new Factory);
    Http::fake();
    $this->get('/integrations/facebook/connect/callback?code=abc&state='.$state)->assertRedirect(url(SETTINGS_URL));

    Http::assertNothingSent();
    Notification::assertNotified('Facebook connection was cancelled or expired. Try again.');
});

it('shows a danger notification when the user cancels', function () {
    setUpApp();
    fakeGraph();
    actAsSuperAdmin();
    $state = startConnect();

    $this->get('/integrations/facebook/connect/callback?error=access_denied&state='.$state)
        ->assertRedirect(url(SETTINGS_URL));

    Notification::assertNotified('Facebook connection was cancelled or expired. Try again.');
    Http::assertNothingSent();
});

it('shows facebook\'s message when the exchange fails', function () {
    setUpApp();
    actAsSuperAdmin();
    $state = startConnect();
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Code was already used.']], 400)]);

    $this->get('/integrations/facebook/connect/callback?code=abc&state='.$state)
        ->assertRedirect(url(SETTINGS_URL));

    Notification::assertNotified('Code was already used.');
    expect(FacebookPage::count())->toBe(0);
});
