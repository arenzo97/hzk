<?php

namespace Tests\Feature\Integrations;

use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use App\Notifications\NewUserNotification;
use DutchCodingCompany\FilamentSocialite\Http\Middleware\PanelFromUrlQuery;
use Filament\Facades\Filament;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
use Tests\TestCase;

class MicrosoftSignInTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-1111-1111-111111111111';

    private Role $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $this->editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);
        $this->editor->givePermissionTo(Permission::create(['name' => 'Update:Page', 'guard_name' => 'web']));

        Integration::for('microsoft')->fill([
            'enabled' => true,
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => [
                'tenants' => [self::TENANT],
                'domains' => ['example.org'],
                'auto_register' => true,
                'default_role_id' => $this->editor->id,
            ],
        ])->save();
    }

    private function fakeMicrosoftUser(array $overrides = []): void
    {
        Socialite::fake('microsoft', OAuthUser::fake(array_merge([
            'id' => 'oid-123',
            'name' => 'Jane Doe',
            'email' => 'jane@example.org',
            'tid' => self::TENANT,
            'givenName' => 'Jane',
            'surname' => 'Doe',
        ], $overrides)));
    }

    private function updateIntegration(array $attributes): void
    {
        $integration = Integration::for('microsoft');
        $integration->fill($attributes)->save();
    }

    private function updateSettings(array $settings): void
    {
        $integration = Integration::for('microsoft');
        $integration->settings = array_merge($integration->settings, $settings);
        $integration->save();
    }

    private function signIn(): TestResponse
    {
        return $this->get('/auth/oauth/callback/microsoft');
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertRedirect('/login');
        $response->assertSessionHas('filament-socialite-login-error');
        $this->assertGuest();
    }

    public function test_login_page_shows_button_only_when_enabled(): void
    {
        $this->get('/login')->assertOk()->assertSee('Microsoft');

        $this->updateIntegration(['enabled' => false]);

        $this->get('/login')->assertOk()->assertDontSee('Microsoft');
    }

    public function test_all_oauth_routes_404_when_disabled(): void
    {
        $this->fakeMicrosoftUser();
        $this->updateIntegration(['enabled' => false]);

        $this->get('/auth/oauth/microsoft')->assertNotFound();
        $this->signIn()->assertNotFound();
        $this->get('/oauth/callback/microsoft?state='.urlencode(PanelFromUrlQuery::encrypt('admin')))->assertNotFound();
    }

    public function test_global_callback_without_state_is_not_found(): void
    {
        $this->fakeMicrosoftUser();

        $this->get('/oauth/callback/microsoft')->assertNotFound();
        $this->get('/oauth/callback/microsoft?state=tampered')->assertNotFound();

        $this->updateIntegration(['enabled' => false]);

        $this->get('/oauth/callback/microsoft')->assertNotFound();
        $this->assertGuest();
    }

    public function test_wrong_tenant_cannot_sign_in_as_existing_admin(): void
    {
        User::factory()->create(['email' => 'jane@example.org']);
        $this->fakeMicrosoftUser(['tid' => '99999999-9999-9999-9999-999999999999']);

        $this->assertRefused($this->signIn());
        $this->assertSame(0, SocialiteUser::count());
    }

    public function test_first_sign_in_creates_editor_without_password(): void
    {
        $this->fakeMicrosoftUser();

        $this->signIn()->assertRedirect('/');

        $this->assertAuthenticated();
        $user = User::sole();
        $this->assertSame('Jane', $user->first_name);
        $this->assertSame('Doe', $user->last_name);
        $this->assertSame('jane@example.org', $user->email);
        $this->assertNull($user->password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('editor'));
        $this->assertTrue(Auth::user()->is($user));

        $link = SocialiteUser::sole();
        $this->assertSame(self::TENANT, $link->tenant_id);
        $this->assertSame('oid-123', $link->provider_id);
        $this->assertSame($user->id, $link->user_id);
    }

    public function test_auto_registered_user_gets_the_welcome_without_a_password(): void
    {
        Notification::fake();
        $this->fakeMicrosoftUser();

        $this->signIn()->assertRedirect('/');

        Notification::assertSentTo(User::sole(), NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === null);
    }

    public function test_signing_in_an_existing_user_sends_no_welcome(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'jane@example.org']);
        $this->fakeMicrosoftUser();

        $this->signIn();

        Notification::assertNothingSent();
    }

    public function test_existing_user_is_linked_by_email_case_insensitively(): void
    {
        $existing = User::factory()->create(['email' => 'jane@example.org']);
        $this->fakeMicrosoftUser(['email' => 'Jane@Example.org']);

        $this->signIn()->assertRedirect('/');

        $this->assertAuthenticatedAs($existing);
        $this->assertSame(1, User::count());
        $this->assertSame($existing->id, SocialiteUser::sole()->user_id);
    }

    public function test_linked_user_is_found_by_oid_after_email_change(): void
    {
        $this->fakeMicrosoftUser();
        $this->signIn();
        $user = User::sole();
        Auth::logout();

        $user->forceFill(['email' => 'renamed@example.org'])->save();

        $this->signIn()->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count());
    }

    public function test_linked_user_refused_after_domain_removed(): void
    {
        $this->fakeMicrosoftUser();
        $this->signIn();
        Auth::logout();

        $this->updateSettings(['domains' => ['other.org']]);

        $this->assertRefused($this->signIn());
    }

    public function test_auto_register_off_refuses_unknown_user(): void
    {
        $this->updateSettings(['auto_register' => false]);
        $this->fakeMicrosoftUser();

        $this->assertRefused($this->signIn());
        $this->assertSame(0, User::count());
    }

    public function test_deleted_default_role_refuses_unknown_user(): void
    {
        $this->editor->delete();
        $this->fakeMicrosoftUser();

        $this->assertRefused($this->signIn());
        $this->assertSame(0, User::count());
    }

    public function test_two_users_matching_email_case_insensitively_are_not_linked(): void
    {
        $this->updateSettings(['auto_register' => false]);
        User::factory()->create(['email' => 'Jane@example.org']);
        User::factory()->create(['email' => 'jane@example.org']);
        $this->fakeMicrosoftUser(['email' => 'JANE@example.org']);

        $this->assertRefused($this->signIn());
        $this->assertSame(0, SocialiteUser::count());
    }

    public function test_ambiguous_email_match_never_auto_registers(): void
    {
        User::factory()->create(['email' => 'Jane@example.org']);
        User::factory()->create(['email' => 'jane@example.org']);
        $this->fakeMicrosoftUser(['email' => 'JANE@example.org']);

        $this->assertRefused($this->signIn());
        $this->assertSame(2, User::count());
        $this->assertSame(0, SocialiteUser::count());
    }

    public function test_refusal_shows_configured_copy(): void
    {
        $this->fakeMicrosoftUser(['email' => 'jane@other.com']);
        $this->signIn()->assertSessionHas('filament-socialite-login-error', "Your organisation or email domain isn't allowed to sign in here.");

        $this->updateSettings(['auto_register' => false]);
        $this->fakeMicrosoftUser();
        $this->signIn()->assertSessionHas('filament-socialite-login-error', 'Ask an administrator to create your account.');
    }

    public function test_cancelled_consent_returns_to_login_instead_of_erroring(): void
    {
        // Microsoft redirects back with ?error=access_denied and no code; the token exchange then fails with a 400.
        Socialite::fake('microsoft', fn () => throw new ClientException(
            'invalid_request',
            new PsrRequest('POST', 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token'),
            new PsrResponse(400),
        ));

        $this->assertRefused($this->get('/auth/oauth/callback/microsoft?error=access_denied'));
        $this->assertSame(0, User::count());
    }

    public function test_unknown_user_refused_when_default_role_gains_edit_rights_and_no_domains(): void
    {
        $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);
        $viewer->givePermissionTo(Permission::create(['name' => 'View:Page', 'guard_name' => 'web']));
        $this->updateSettings(['domains' => [], 'default_role_id' => $viewer->id]);

        // Saved while safe; the role later gains editing rights.
        $viewer->givePermissionTo('Update:Page');

        Log::spy();
        $this->fakeMicrosoftUser();

        $this->assertRefused($this->signIn());
        $this->assertSame(0, User::count());
        Log::shouldHaveReceived('warning')->with('sign-in refused', Mockery::on(
            fn (array $context) => $context['reason'] === 'UnsafeAutoRegister'
                && ! in_array('client-secret', $context, true),
        ));
    }

    public function test_unreadable_credentials_hide_provider_without_breaking_login(): void
    {
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);
        $this->fakeMicrosoftUser();

        $this->get('/login')->assertOk()->assertDontSee('Microsoft');
        $this->get('/auth/oauth/microsoft')->assertNotFound();
        $this->signIn()->assertNotFound();
        $this->assertGuest();
    }
}
