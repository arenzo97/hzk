<?php

namespace Tests\Feature\Portal\PortalSignInTest;

use App\Models\Integration;
use App\Models\PortalSection;
use App\Models\SocialiteUser;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

const TENANT = '11111111-1111-1111-1111-111111111111';
const PORTAL = 'http://portal.hzk.test';

beforeEach(function () {
    $this->editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);

    Integration::for('microsoft')->fill([
        'enabled' => true,
        'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
        'settings' => [
            'tenants' => [TENANT],
            'domains' => ['example.org'],
            'auto_register' => true,
            'default_role_id' => $this->editor->id,
        ],
    ])->save();

    Socialite::fake('microsoft', OAuthUser::fake([
        'id' => 'oid-123',
        'name' => 'Jane Doe',
        'email' => 'jane@example.org',
        'tid' => TENANT,
        'givenName' => 'Jane',
        'surname' => 'Doe',
    ]));
});

it('never creates an account on the portal, even with auto-register on', function () {
    $this->get(PORTAL.'/auth/oauth/callback/microsoft')
        ->assertRedirect(PORTAL.'/login')
        ->assertSessionHas('filament-socialite-login-error');

    $this->assertGuest();
    expect(User::where('email', 'jane@example.org')->exists())->toBeFalse()
        ->and(SocialiteUser::count())->toBe(0);
});

it('signs a known user in on the portal without assigning a role', function () {
    $user = User::factory()->create(['email' => 'jane@example.org']);
    $section = PortalSection::factory()->create();
    Members::add($section, $user);

    $this->get(PORTAL.'/auth/oauth/callback/microsoft')->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->roles)->toHaveCount(0);
});

it('builds the redirect url from the portal host on portal requests', function () {
    $this->get(PORTAL.'/auth/oauth/callback/microsoft');

    expect(config('services.microsoft.redirect'))->toBe(PORTAL.'/auth/oauth/callback/microsoft');
});

it('keeps the admin host for admin requests', function () {
    $this->get('http://admin.hzk.test/auth/oauth/callback/microsoft');

    expect(config('services.microsoft.redirect'))->toBe('http://admin.hzk.test/auth/oauth/callback/microsoft');
});
