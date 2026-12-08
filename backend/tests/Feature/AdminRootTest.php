<?php

namespace Tests\Feature\AdminRootTest;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;

it('serves the dashboard at the root', function () {
    $this->get('/')->assertRedirect('/login');

    Filament::setCurrentPanel('admin');
    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

    $this->actingAs($user)->get('/')->assertOk();
});

it('redirects old admin urls permanently', function () {
    $this->get('/admin')->assertStatus(301)->assertRedirect('/');
    $this->get('/admin/site-settings?x=1')->assertStatus(301)->assertRedirect('/site-settings?x=1');
});

it('never redirects old admin urls off the site', function (string $url, string $expected) {
    $response = $this->get($url)->assertStatus(301);
    $location = $response->headers->get('Location');

    $parts = parse_url($location);
    expect($location)->not->toStartWith('//')
        ->not->toContain('\\')
        ->and($parts['host'])->toBe(parse_url(config('app.url'), PHP_URL_HOST))
        ->and($parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : ''))->toBe($expected);
})->with([
    'double slash' => ['/admin//evil.com', '/evil.com'],
    'encoded slash' => ['/admin/%2Fevil.com', '/evil.com'],
    'two encoded slashes' => ['/admin/%2F%2Fevil.com', '/evil.com'],
    'triple slash with query' => ['/admin///evil.com?a=1', '/evil.com?a=1'],
    'encoded backslash' => ['/admin/%5Cevil.com', '/evil.com'],
]);

it('serves the sign-in callback at the expected path', function () {
    expect(route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft'], false))
        ->toBe('/auth/oauth/callback/microsoft')
        ->and(route('oauth.callback', ['provider' => 'microsoft'], false))
        ->toBe('/oauth/callback/microsoft')
        ->and(Route::has('oauth.callback'))->toBeTrue();
});

it('serves the link callback at the expected path', function () {
    expect(route('filament.admin.integrations.link.callback', ['provider' => 'microsoft'], false))
        ->toBe('/integrations/microsoft/link/callback');
});

it('leaves api routes unaffected', function () {
    $this->getJson('/api/settings')->assertOk();
});
