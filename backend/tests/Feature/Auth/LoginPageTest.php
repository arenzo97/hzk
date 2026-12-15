<?php

namespace Tests\Feature\Auth\LoginPageTest;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\PasswordLogin;
use App\Integrations\IntegrationRegistry;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

const PASSWORD_INPUT = 'type="password"';

const SSO_BUTTON = '/auth/oauth/microsoft';

beforeEach(function () {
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
});

function disableSso(): void
{
    Integration::for('microsoft')->fill(['enabled' => false])->save();
}

it('shows only sso on the login when it is usable', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('Microsoft')
        ->assertSee(SSO_BUTTON)
        ->assertSee('Try another way')
        ->assertSee('/login/password')
        ->assertDontSee(PASSWORD_INPUT, false);
});

it('shows the password form on the login when no sso is usable', function () {
    disableSso();

    $this->get('/login')
        ->assertOk()
        ->assertSee(PASSWORD_INPUT, false)
        ->assertDontSee('Try another way')
        ->assertDontSee(SSO_BUTTON);
});

it('shows the form and a back link on the password page', function () {
    $this->get('/login/password')
        ->assertOk()
        ->assertSee('type="email"', false)
        ->assertSee(PASSWORD_INPUT, false)
        ->assertSee('Back to Microsoft 365 sign-in')
        ->assertDontSee(SSO_BUTTON)
        ->assertDontSee('Try another way');
});

it('names the password route', function () {
    expect(route('filament.admin.auth.login.password', absolute: false))->toBe('/login/password');
});

it('logs in with a password from the password page', function () {
    $user = User::factory()->create([
        'email' => 'admin@example.org',
        'password' => Hash::make('correct-horse'),
    ])->assignRole(Role::create(['name' => 'editor']));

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
});

it('redirects authenticated users away from the password page', function () {
    $this->actingAs(User::factory()->create())
        ->get('/login/password')
        ->assertRedirect(Filament::getUrl());
});

it('shows the sso refusal message on the login', function () {
    $this->withSession(['filament-socialite-login-error' => 'Your account is not allowed to sign in here.'])
        ->get('/login')
        ->assertOk()
        ->assertSee('Your account is not allowed to sign in here.');
});

it('keeps the password page reachable when sso is usable', function () {
    $this->get('/login')->assertOk()->assertSee('Try another way');

    $this->get('/login/password')->assertOk()->assertSee(PASSWORD_INPUT, false);
});

it('has no back link on the password page without sso', function () {
    disableSso();

    $this->get('/login/password')
        ->assertOk()
        ->assertSee(PASSWORD_INPUT, false)
        ->assertDontSee('Back to');
});

it('shows the provider logo on the sso button', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect($html)->toMatch('#<a[^>]*/auth/oauth/microsoft[^>]*>.*?<img[^>]*src="/images/integrations/microsoft\.svg"#s');
});

it('falls back to an icon on the sso button without a logo', function () {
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

    expect($html)->toContain(SSO_BUTTON)
        ->not->toContain('/images/integrations/microsoft.svg')
        ->not->toMatch('#<a[^>]*/auth/oauth/microsoft[^>]*>.*?<img#s');
});

it('shares one throttle bucket between the password and sso login pages', function () {
    $user = User::factory()->create(['password' => Hash::make('right-password')]);
    disableSso();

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
});

it('refuses password authentication on the login while sso is usable', function () {
    $user = User::factory()->create(['password' => Hash::make('right-password')]);

    Livewire::test(Login::class)
        ->set('data.email', $user->email)
        ->set('data.password', 'right-password')
        ->call('authenticate')
        ->assertNotFound();

    $this->assertGuest();
});
