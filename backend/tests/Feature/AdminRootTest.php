<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminRootTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_is_served_at_root(): void
    {
        $this->get('/')->assertRedirect('/login');

        Filament::setCurrentPanel('admin');
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

        $this->actingAs($user)->get('/')->assertOk();
    }

    public function test_old_admin_urls_redirect_permanently(): void
    {
        $this->get('/admin')->assertStatus(301)->assertRedirect('/');
        $this->get('/admin/site-settings?x=1')->assertStatus(301)->assertRedirect('/site-settings?x=1');
    }

    public static function openRedirectAttempts(): array
    {
        return [
            'double slash' => ['/admin//evil.com', '/evil.com'],
            'encoded slash' => ['/admin/%2Fevil.com', '/evil.com'],
            'two encoded slashes' => ['/admin/%2F%2Fevil.com', '/evil.com'],
            'triple slash with query' => ['/admin///evil.com?a=1', '/evil.com?a=1'],
            'encoded backslash' => ['/admin/%5Cevil.com', '/evil.com'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openRedirectAttempts')]
    public function test_old_admin_redirect_never_leaves_the_site(string $url, string $expected): void
    {
        $response = $this->get($url)->assertStatus(301);
        $location = $response->headers->get('Location');

        $parts = parse_url($location);
        $this->assertFalse(str_starts_with($location, '//'));
        $this->assertStringNotContainsString('\\', $location);
        $this->assertSame(parse_url(config('app.url'), PHP_URL_HOST), $parts['host']);
        $this->assertSame($expected, $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : ''));
    }

    public function test_sign_in_callback_route_path(): void
    {
        $this->assertSame(
            '/auth/oauth/callback/microsoft',
            route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft'], false),
        );
        $this->assertSame(
            '/oauth/callback/microsoft',
            route('oauth.callback', ['provider' => 'microsoft'], false),
        );
        $this->assertTrue(Route::has('oauth.callback'));
    }

    public function test_link_callback_route_path(): void
    {
        $this->assertSame(
            '/integrations/microsoft/link/callback',
            route('filament.admin.integrations.link.callback', ['provider' => 'microsoft'], false),
        );
    }

    public function test_api_routes_unaffected(): void
    {
        $this->getJson('/api/settings')->assertOk();
    }
}
