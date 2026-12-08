<?php

namespace Tests\Feature\Integrations\MicrosoftSignInTest;

use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use App\Notifications\NewUserNotification;
use DutchCodingCompany\FilamentSocialite\Http\Middleware\PanelFromUrlQuery;
use Filament\Facades\Filament;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-1111-1111-1111-111111111111';

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    $this->editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);
    $this->editor->givePermissionTo(Permission::create(['name' => 'Update:Page', 'guard_name' => 'web']));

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
});

function fakeMicrosoftUser(array $overrides = []): void
{
    Socialite::fake('microsoft', OAuthUser::fake(array_merge([
        'id' => 'oid-123',
        'name' => 'Jane Doe',
        'email' => 'jane@example.org',
        'tid' => TENANT,
        'givenName' => 'Jane',
        'surname' => 'Doe',
    ], $overrides)));
}

function updateIntegration(array $attributes): void
{
    Integration::for('microsoft')->fill($attributes)->save();
}

function updateSettings(array $settings): void
{
    $integration = Integration::for('microsoft');
    $integration->settings = array_merge($integration->settings, $settings);
    $integration->save();
}

function signIn(): TestResponse
{
    return test()->get('/auth/oauth/callback/microsoft');
}

function expectRefused(TestResponse $response): void
{
    $response->assertRedirect('/login');
    $response->assertSessionHas('filament-socialite-login-error');
    test()->assertGuest();
}

it('shows the login button only when enabled', function () {
    $this->get('/login')->assertOk()->assertSee('Microsoft');

    updateIntegration(['enabled' => false]);

    $this->get('/login')->assertOk()->assertDontSee('Microsoft');
});

it('404s every oauth route when disabled', function () {
    fakeMicrosoftUser();
    updateIntegration(['enabled' => false]);

    $this->get('/auth/oauth/microsoft')->assertNotFound();
    signIn()->assertNotFound();
    $this->get('/oauth/callback/microsoft?state='.urlencode(PanelFromUrlQuery::encrypt('admin')))->assertNotFound();
});

it('404s the global callback without a valid state', function () {
    fakeMicrosoftUser();

    $this->get('/oauth/callback/microsoft')->assertNotFound();
    $this->get('/oauth/callback/microsoft?state=tampered')->assertNotFound();

    updateIntegration(['enabled' => false]);

    $this->get('/oauth/callback/microsoft')->assertNotFound();
    $this->assertGuest();
});

it('stops a wrong tenant from signing in as an existing admin', function () {
    User::factory()->create(['email' => 'jane@example.org']);
    fakeMicrosoftUser(['tid' => '99999999-9999-9999-9999-999999999999']);

    expectRefused(signIn());
    expect(SocialiteUser::count())->toBe(0);
});

it('creates an editor without a password on first sign-in', function () {
    fakeMicrosoftUser();

    signIn()->assertRedirect('/');

    $this->assertAuthenticated();
    $user = User::sole();
    expect($user)
        ->first_name->toBe('Jane')
        ->last_name->toBe('Doe')
        ->email->toBe('jane@example.org')
        ->password->toBeNull()
        ->email_verified_at->not->toBeNull()
        ->and($user->hasRole('editor'))->toBeTrue()
        ->and(Auth::user()->is($user))->toBeTrue();

    expect(SocialiteUser::sole())
        ->tenant_id->toBe(TENANT)
        ->provider_id->toBe('oid-123')
        ->user_id->toBe($user->id);
});

it('sends an auto-registered user the welcome without a password', function () {
    Notification::fake();
    fakeMicrosoftUser();

    signIn()->assertRedirect('/');

    Notification::assertSentTo(User::sole(), NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === null);
});

it('sends no welcome when an existing user signs in', function () {
    Notification::fake();
    User::factory()->create(['email' => 'jane@example.org']);
    fakeMicrosoftUser();

    signIn();

    Notification::assertNothingSent();
});

it('links an existing user by email, ignoring case', function () {
    $existing = User::factory()->create(['email' => 'jane@example.org']);
    fakeMicrosoftUser(['email' => 'Jane@Example.org']);

    signIn()->assertRedirect('/');

    $this->assertAuthenticatedAs($existing);
    expect(User::count())->toBe(1)
        ->and(SocialiteUser::sole()->user_id)->toBe($existing->id);
});

it('finds a linked user by oid after their email changes', function () {
    fakeMicrosoftUser();
    signIn();
    $user = User::sole();
    Auth::logout();

    $user->forceFill(['email' => 'renamed@example.org'])->save();

    signIn()->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
});

it('refuses a linked user after their domain is removed', function () {
    fakeMicrosoftUser();
    signIn();
    Auth::logout();

    updateSettings(['domains' => ['other.org']]);

    expectRefused(signIn());
});

it('refuses an unknown user when auto-register is off', function () {
    updateSettings(['auto_register' => false]);
    fakeMicrosoftUser();

    expectRefused(signIn());
    expect(User::count())->toBe(0);
});

it('refuses an unknown user when the default role was deleted', function () {
    $this->editor->delete();
    fakeMicrosoftUser();

    expectRefused(signIn());
    expect(User::count())->toBe(0);
});

it('does not link when two users match the email ignoring case', function () {
    updateSettings(['auto_register' => false]);
    User::factory()->create(['email' => 'Jane@example.org']);
    User::factory()->create(['email' => 'jane@example.org']);
    fakeMicrosoftUser(['email' => 'JANE@example.org']);

    expectRefused(signIn());
    expect(SocialiteUser::count())->toBe(0);
});

it('never auto-registers on an ambiguous email match', function () {
    User::factory()->create(['email' => 'Jane@example.org']);
    User::factory()->create(['email' => 'jane@example.org']);
    fakeMicrosoftUser(['email' => 'JANE@example.org']);

    expectRefused(signIn());
    expect(User::count())->toBe(2)
        ->and(SocialiteUser::count())->toBe(0);
});

it('shows the configured copy on refusal', function () {
    fakeMicrosoftUser(['email' => 'jane@other.com']);
    signIn()->assertSessionHas('filament-socialite-login-error', "Your organisation or email domain isn't allowed to sign in here.");

    updateSettings(['auto_register' => false]);
    fakeMicrosoftUser();
    signIn()->assertSessionHas('filament-socialite-login-error', 'Ask an administrator to create your account.');
});

it('returns to the login instead of erroring when consent is cancelled', function () {
    // Microsoft redirects back with ?error=access_denied and no code; the token exchange then fails with a 400.
    Socialite::fake('microsoft', fn () => throw new ClientException(
        'invalid_request',
        new PsrRequest('POST', 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token'),
        new PsrResponse(400),
    ));

    expectRefused($this->get('/auth/oauth/callback/microsoft?error=access_denied'));
    expect(User::count())->toBe(0);
});

it('refuses an unknown user when the default role gains edit rights and there are no domains', function () {
    $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);
    $viewer->givePermissionTo(Permission::create(['name' => 'View:Page', 'guard_name' => 'web']));
    updateSettings(['domains' => [], 'default_role_id' => $viewer->id]);

    // Saved while safe; the role later gains editing rights.
    $viewer->givePermissionTo('Update:Page');

    Log::spy();
    fakeMicrosoftUser();

    expectRefused(signIn());
    expect(User::count())->toBe(0);
    Log::shouldHaveReceived('warning')->with('sign-in refused', Mockery::on(
        fn (array $context) => $context['reason'] === 'UnsafeAutoRegister'
            && ! in_array('client-secret', $context, true),
    ));
});

it('hides the provider without breaking the login when credentials are unreadable', function () {
    DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);
    fakeMicrosoftUser();

    $this->get('/login')->assertOk()->assertDontSee('Microsoft');
    $this->get('/auth/oauth/microsoft')->assertNotFound();
    signIn()->assertNotFound();
    $this->assertGuest();
});
