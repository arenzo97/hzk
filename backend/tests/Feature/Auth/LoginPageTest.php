<?php

namespace Tests\Feature\Auth;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\PasswordLogin;
use App\Integrations\IntegrationRegistry;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class LoginPageTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD_INPUT = 'type="password"';

    private const SSO_BUTTON = '/auth/oauth/microsoft';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        Integration::for('microsoft')->fill([
            'enabled' => true,
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => [
                'tenants' => ['11111111-1111-1111-1111-111111111111'],
                'domains' => ['example.org'],
                'auto_register' => false,
            ],
        ])->save();
    }

    private function disableSso(): void
    {
        Integration::for('microsoft')->fill(['enabled' => false])->save();
    }

    public function test_login_shows_only_sso_when_usable(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Microsoft')
            ->assertSee(self::SSO_BUTTON)
            ->assertSee('Try another way')
            ->assertSee('/login/password')
            ->assertDontSee(self::PASSWORD_INPUT, false);
    }

    public function test_login_shows_password_form_when_no_sso_usable(): void
    {
        $this->disableSso();

        $this->get('/login')
            ->assertOk()
            ->assertSee(self::PASSWORD_INPUT, false)
            ->assertDontSee('Try another way')
            ->assertDontSee(self::SSO_BUTTON);
    }

    public function test_password_page_shows_form_and_back_link(): void
    {
        $this->get('/login/password')
            ->assertOk()
            ->assertSee('type="email"', false)
            ->assertSee(self::PASSWORD_INPUT, false)
            ->assertSee('Back to Microsoft 365 sign-in')
            ->assertDontSee(self::SSO_BUTTON)
            ->assertDontSee('Try another way');
    }

    public function test_password_route_name(): void
    {
        $this->assertSame('/login/password', route('filament.admin.auth.login.password', absolute: false));
    }

    public function test_password_login_works_from_password_page(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.org',
            'password' => Hash::make('correct-horse'),
        ]);

        Livewire::test(PasswordLogin::class)
            ->fillForm(['email' => 'admin@example.org', 'password' => 'wrong'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        Livewire::test(PasswordLogin::class)
            ->fillForm(['email' => 'admin@example.org', 'password' => 'correct-horse'])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($user);
    }

    public function test_password_page_redirects_authenticated_users(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/login/password')
            ->assertRedirect(Filament::getUrl());
    }

    public function test_sso_refusal_message_shows_on_login(): void
    {
        $this->withSession(['filament-socialite-login-error' => 'Your account is not allowed to sign in here.'])
            ->get('/login')
            ->assertOk()
            ->assertSee('Your account is not allowed to sign in here.');
    }

    public function test_password_page_reachable_when_sso_usable(): void
    {
        $this->get('/login')->assertOk()->assertSee('Try another way');

        $this->get('/login/password')->assertOk()->assertSee(self::PASSWORD_INPUT, false);
    }

    public function test_password_page_without_sso_has_no_back_link(): void
    {
        $this->disableSso();

        $this->get('/login/password')
            ->assertOk()
            ->assertSee(self::PASSWORD_INPUT, false)
            ->assertDontSee('Back to');
    }

    public function test_sso_button_shows_provider_logo(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '#<a[^>]*/auth/oauth/microsoft[^>]*>.*?<img[^>]*src="/images/integrations/microsoft\.svg"#s',
            $html,
        );
    }

    public function test_sso_button_falls_back_to_icon_without_logo(): void
    {
        $definition = new class extends MicrosoftIntegration
        {
            public function logo(): ?string
            {
                return null;
            }
        };

        $this->app->instance(IntegrationRegistry::class, new class($definition) extends IntegrationRegistry
        {
            public function __construct(private MicrosoftIntegration $fake) {}

            public function signIn(): array
            {
                return ['microsoft' => $this->fake];
            }
        });

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString(self::SSO_BUTTON, $html);
        $this->assertStringNotContainsString('/images/integrations/microsoft.svg', $html);
        $this->assertDoesNotMatchRegularExpression('#<a[^>]*/auth/oauth/microsoft[^>]*>.*?<img#s', $html);
    }

    public function test_password_and_sso_login_pages_share_one_throttle_bucket(): void
    {
        $user = User::factory()->create(['password' => Hash::make('right-password')]);
        $this->disableSso();

        for ($i = 0; $i < 5; $i++) {
            Livewire::test(PasswordLogin::class)
                ->fillForm(['email' => $user->email, 'password' => 'wrong'])
                ->call('authenticate');
        }

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'right-password'])
            ->call('authenticate')
            ->assertNotified();

        $this->assertGuest();
    }

    public function test_login_authenticate_is_refused_while_sso_is_usable(): void
    {
        $user = User::factory()->create(['password' => Hash::make('right-password')]);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'right-password')
            ->call('authenticate')
            ->assertNotFound();

        $this->assertGuest();
    }
}
