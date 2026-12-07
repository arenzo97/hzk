<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\IntegrationView;
use App\Integrations\Mail\GraphTransportFactory;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;

class IntegrationViewMailTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<int, MockResponse> */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        config(['app.timezone' => 'UTC']);

        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($this->responses) ?? throw new \LogicException("Unexpected request to {$url}");
        });

        $this->app->instance(GraphTransportFactory::class, new GraphTransportFactory($client, delayMs: 0));
    }

    private function actAsSuperAdmin(): User
    {
        $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create(['email' => 'admin@example.com']);
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $settings */
    private function store(array $settings = [], bool $enabled = true): void
    {
        Integration::for('microsoft')->fill([
            'enabled' => $enabled,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => $settings + ['tenants' => [self::TENANT], 'domains' => ['example.com'], 'auto_register' => false],
        ])->save();
    }

    /** @param array<string, mixed> $settings */
    private function storeWithMail(array $settings = []): void
    {
        $this->store($settings + ['mail_from_address' => 'noreply@example.com', 'mail_from_name' => 'Website', 'mail_enabled' => false]);
    }

    private function page(): Testable
    {
        return Livewire::test(IntegrationView::class, ['integration' => 'microsoft']);
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('email', 'content');
    }

    private function token(): MockResponse
    {
        return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
    }

    private function respond(int $code, string $body = ''): MockResponse
    {
        return new MockResponse($body, ['http_code' => $code]);
    }

    public function test_email_section_shows_settings_and_no_emails_yet(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();

        $this->get('/integrations/microsoft')
            ->assertOk()
            ->assertSeeInOrder(['New users', 'Email', 'Redirect URIs'])
            ->assertSee('Website &lt;noreply@example.com&gt;', false)
            ->assertSee(self::TENANT)
            ->assertSee('No emails sent yet')
            ->assertSee('Mail.Send')
            ->assertSee('Send test email')
            ->assertSee('Turn on email');
    }

    public function test_setup_instructions_wrap_long_lines(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();

        $this->get('/integrations/microsoft')
            ->assertSee('<pre style="white-space: pre-wrap; overflow-wrap: anywhere;"><code>Connect-ExchangeOnline', false)
            ->assertSee('style="overflow-wrap: anywhere;"', false);
    }

    public function test_email_section_shows_not_set_up_without_a_sender(): void
    {
        $this->actAsSuperAdmin();
        $this->store();

        $this->page()
            ->assertSee('Not set up')
            ->assertActionDisabled($this->action('turnOnMail'))
            ->assertActionDisabled($this->action('sendTestEmail'));
    }

    public function test_last_send_shows_failure_when_newer_than_success(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        DB::table('integrations')->where('key', 'microsoft')->update([
            'mail_last_success_at' => '2026-12-05 13:00:00',
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'ErrorAccessDenied: not allowed',
        ]);

        $this->page()
            ->assertSee('Last failure: 5 Dec 2026, 14:02')
            ->assertDontSee('14:02 ·')
            ->assertSeeInOrder(['Last failure: 5 Dec 2026, 14:02', 'Error details', 'ErrorAccessDenied: not allowed'])
            ->assertDontSee('Last successful');
    }

    public function test_stored_raw_errors_are_shown_readably(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        DB::table('integrations')->where('key', 'microsoft')->update([
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'Unable to send an email: {"error":{"code":"ErrorAccessDenied","message":"Access is denied.","innererror":{"internalexception":{"message":"No Mail.Send permission.","type":"Micro',
        ]);

        $this->page()
            ->assertSee('ErrorAccessDenied: No Mail.Send permission.')
            ->assertDontSee('innererror');
    }

    public function test_last_send_shows_success_when_newer_than_failure(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        DB::table('integrations')->where('key', 'microsoft')->update([
            'mail_last_success_at' => '2026-12-05 14:10:00',
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'ErrorAccessDenied: not allowed',
        ]);

        $this->page()
            ->assertSee('Last successful: 5 Dec 2026, 14:10')
            ->assertDontSee('Last failure')
            ->assertDontSee('Error details')
            ->assertDontSee('ErrorAccessDenied');
    }

    public function test_send_test_email_goes_through_graph_even_when_mail_is_off(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        $this->responses = [$this->token(), $this->respond(202)];

        $this->page()
            ->callAction($this->action('sendTestEmail'))
            ->assertNotified('Test email sent to admin@example.com');

        $body = json_decode($this->requests[1]['options']['body'], true);
        $this->assertSame('admin@example.com', $body['message']['toRecipients'][0]['emailAddress']['address']);
        $this->assertSame('noreply@example.com', $body['message']['from']['emailAddress']['address']);
        $this->assertFalse(Integration::for('microsoft')->settings['mail_enabled']);
        $this->assertNotNull(Integration::for('microsoft')->mail_last_success_at);
    }

    public function test_send_test_email_failure_shows_the_graph_error(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        $this->responses = [$this->token(), $this->respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

        $this->page()
            ->callAction($this->action('sendTestEmail'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('Test email failed')
                    ->body('ErrorAccessDenied')
                    ->persistent(),
            );

        $this->assertStringContainsString('ErrorAccessDenied', Integration::for('microsoft')->mail_last_error);
    }

    public function test_turn_on_mail_requires_a_successful_test(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        $this->responses = [$this->token(), $this->respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

        $this->page()
            ->callAction($this->action('turnOnMail'))
            ->assertNotified('Test email failed');

        $this->assertFalse(Integration::for('microsoft')->settings['mail_enabled']);

        $this->responses = [$this->respond(202)];

        $this->page()
            ->callAction($this->action('turnOnMail'))
            ->assertNotified('Email is on');

        $this->assertTrue(Integration::for('microsoft')->settings['mail_enabled']);
    }

    public function test_turn_off_mail_only_changes_mail_enabled(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail(['mail_enabled' => true]);
        $before = Integration::for('microsoft');

        $this->page()
            ->assertDontSee('Turn on email')
            ->callAction($this->action('turnOffMail'))
            ->assertNotified('Email is off');

        $after = Integration::for('microsoft');
        $this->assertFalse($after->settings['mail_enabled']);
        $this->assertEquals(array_replace($before->settings, ['mail_enabled' => false]), $after->settings);
        $this->assertTrue($after->enabled);
    }

    public function test_edit_mail_prefills_the_single_tenant_and_saves_through_the_writer(): void
    {
        $this->actAsSuperAdmin();
        $this->store();

        $this->page()
            ->mountAction($this->action('edit'))
            ->assertSchemaStateSet([
                'settings.mail_from_address' => null,
                'settings.mail_tenant' => self::TENANT,
            ])
            ->fillForm([
                'settings.mail_from_address' => ' noreply@example.com ',
                'settings.mail_from_name' => 'Website',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $settings = Integration::for('microsoft')->settings;
        $this->assertSame('noreply@example.com', $settings['mail_from_address']);
        $this->assertSame('Website', $settings['mail_from_name']);
        $this->assertSame(self::TENANT, $settings['mail_tenant']);
    }

    public function test_edit_mail_rejects_an_invalid_sender(): void
    {
        $this->actAsSuperAdmin();
        $this->store(['tenants' => [self::TENANT, self::OTHER_TENANT]]);

        $this->page()
            ->mountAction($this->action('edit'))
            ->assertSchemaStateSet(['settings.mail_tenant' => null])
            ->fillForm(['settings.mail_from_address' => 'not-an-email'])
            ->callMountedAction()
            ->assertHasActionErrors();

        $this->assertArrayNotHasKey('mail_from_address', Integration::for('microsoft')->settings);
    }

    public function test_warns_when_the_default_mailer_bypasses_the_integration(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail(['mail_enabled' => true]);

        config(['mail.default' => 'log']);
        $this->page()->assertSee('MAIL_MAILER is set to “log”, so the app’s emails don’t go through this integration. Set MAIL_MAILER=integrations.');

        config(['mail.default' => 'integrations']);
        $this->page()->assertDontSee('MAIL_MAILER is set to');
    }

    public function test_header_actions_are_labelled_for_sign_in(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail();
        $integration = Integration::for('microsoft');
        $integration->credentials = ['secret_expires_at' => now()->addDays(5)->toDateString()] + $integration->credentials;
        $integration->save();

        $this->get('/integrations/microsoft')
            ->assertSee('Turn off sign-in')
            ->assertDontSee('Turn on sign-in')
            ->assertSee('Sign-in and email stop working when the secret expires.', false);
    }

    public function test_non_super_admins_cannot_call_mail_actions(): void
    {
        $this->actAsSuperAdmin();
        $this->storeWithMail(['mail_enabled' => true]);

        $page = $this->page()->mountAction($this->action('turnOffMail'));

        $this->actingAs(User::factory()->create());

        $page->callMountedAction()->assertForbidden();

        $this->assertTrue(Integration::for('microsoft')->settings['mail_enabled']);
        $this->assertSame([], $this->requests);
    }
}
