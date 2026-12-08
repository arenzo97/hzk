<?php

namespace Tests\Feature\Integrations\IntegrationViewMailTest;

use App\Filament\Pages\IntegrationView;
use App\Integrations\Mail\GraphTransportFactory;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

const TENANT = '11111111-2222-3333-4444-555555555555';

const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    config(['app.timezone' => 'UTC']);

    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    $this->requests = [];

    /** @var array<int, MockResponse> */
    $this->responses = [];

    $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return array_shift($this->responses) ?? throw new LogicException("Unexpected request to {$url}");
    });

    $this->app->instance(GraphTransportFactory::class, new GraphTransportFactory($client, delayMs: 0));
});

function actAsSuperAdmin(): User
{
    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $user = User::factory()->create(['email' => 'admin@example.com']);
    $user->assignRole($role);
    test()->actingAs($user);

    return $user;
}

/** @param array<string, mixed> $settings */
function store(array $settings = [], bool $enabled = true): void
{
    Integration::for('microsoft')->fill([
        'enabled' => $enabled,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => $settings + ['tenants' => [TENANT], 'domains' => ['example.com'], 'auto_register' => false],
    ])->save();
}

/** @param array<string, mixed> $settings */
function storeWithMail(array $settings = []): void
{
    store($settings + ['mail_from_address' => 'noreply@example.com', 'mail_from_name' => 'Website', 'mail_enabled' => false]);
}

function page(): Testable
{
    return Livewire::test(IntegrationView::class, ['integration' => 'microsoft']);
}

function emailAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('email', 'content');
}

function token(): MockResponse
{
    return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
}

function respond(int $code, string $body = ''): MockResponse
{
    return new MockResponse($body, ['http_code' => $code]);
}

function setLastSend(array $columns): void
{
    DB::table('integrations')->where('key', 'microsoft')->update($columns);
}

it('shows the email settings and that no emails have been sent yet', function () {
    actAsSuperAdmin();
    storeWithMail();

    $this->get('/integrations/microsoft')
        ->assertOk()
        ->assertSeeInOrder(['New users', 'Email', 'Redirect URIs'])
        ->assertSee('Website &lt;noreply@example.com&gt;', false)
        ->assertSee(TENANT)
        ->assertSee('No emails sent yet')
        ->assertSee('Mail.Send')
        ->assertSee('Send test email')
        ->assertSee('Turn on email');
});

it('wraps long lines in the setup instructions', function () {
    actAsSuperAdmin();
    storeWithMail();

    $this->get('/integrations/microsoft')
        ->assertSee('<pre style="white-space: pre-wrap; overflow-wrap: anywhere;"><code>Connect-ExchangeOnline', false)
        ->assertSee('style="overflow-wrap: anywhere;"', false);
});

it('shows email as not set up without a sender', function () {
    actAsSuperAdmin();
    store();

    page()
        ->assertSee('Not set up')
        ->assertActionDisabled(emailAction('turnOnMail'))
        ->assertActionDisabled(emailAction('sendTestEmail'));
});

describe('last send', function () {
    it('shows the failure when it is newer than the success', function () {
        actAsSuperAdmin();
        storeWithMail();
        setLastSend([
            'mail_last_success_at' => '2026-12-05 13:00:00',
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'ErrorAccessDenied: not allowed',
        ]);

        page()
            ->assertSee('Last failure: 5 Dec 2026, 14:02')
            ->assertDontSee('14:02 ·')
            ->assertSeeInOrder(['Last failure: 5 Dec 2026, 14:02', 'Error details', 'ErrorAccessDenied: not allowed'])
            ->assertDontSee('Last successful');
    });

    it('shows stored raw errors readably', function () {
        actAsSuperAdmin();
        storeWithMail();
        setLastSend([
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'Unable to send an email: {"error":{"code":"ErrorAccessDenied","message":"Access is denied.","innererror":{"internalexception":{"message":"No Mail.Send permission.","type":"Micro',
        ]);

        page()
            ->assertSee('ErrorAccessDenied: No Mail.Send permission.')
            ->assertDontSee('innererror');
    });

    it('shows the success when it is newer than the failure', function () {
        actAsSuperAdmin();
        storeWithMail();
        setLastSend([
            'mail_last_success_at' => '2026-12-05 14:10:00',
            'mail_last_failure_at' => '2026-12-05 14:02:00',
            'mail_last_error' => 'ErrorAccessDenied: not allowed',
        ]);

        page()
            ->assertSee('Last successful: 5 Dec 2026, 14:10')
            ->assertDontSee('Last failure')
            ->assertDontSee('Error details')
            ->assertDontSee('ErrorAccessDenied');
    });
});

it('sends the test email through graph even when mail is off', function () {
    actAsSuperAdmin();
    storeWithMail();
    $this->responses = [token(), respond(202)];

    page()
        ->callAction(emailAction('sendTestEmail'))
        ->assertNotified('Test email sent to admin@example.com');

    $body = json_decode($this->requests[1]['options']['body'], true);
    expect($body['message']['toRecipients'][0]['emailAddress']['address'])->toBe('admin@example.com')
        ->and($body['message']['from']['emailAddress']['address'])->toBe('noreply@example.com')
        ->and(Integration::for('microsoft')->settings['mail_enabled'])->toBeFalse()
        ->and(Integration::for('microsoft')->mail_last_success_at)->not->toBeNull();
});

it('shows the graph error when the test email fails', function () {
    actAsSuperAdmin();
    storeWithMail();
    $this->responses = [token(), respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

    page()
        ->callAction(emailAction('sendTestEmail'))
        ->assertNotified(
            Notification::make()
                ->danger()
                ->title('Test email failed')
                ->body('ErrorAccessDenied')
                ->persistent(),
        );

    expect(Integration::for('microsoft')->mail_last_error)->toContain('ErrorAccessDenied');
});

it('only turns mail on after a successful test', function () {
    actAsSuperAdmin();
    storeWithMail();
    $this->responses = [token(), respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

    page()
        ->callAction(emailAction('turnOnMail'))
        ->assertNotified('Test email failed');

    expect(Integration::for('microsoft')->settings['mail_enabled'])->toBeFalse();

    $this->responses = [respond(202)];

    page()
        ->callAction(emailAction('turnOnMail'))
        ->assertNotified('Email is on');

    expect(Integration::for('microsoft')->settings['mail_enabled'])->toBeTrue();
});

it('only changes mail_enabled when mail is turned off', function () {
    actAsSuperAdmin();
    storeWithMail(['mail_enabled' => true]);
    $before = Integration::for('microsoft');

    page()
        ->assertDontSee('Turn on email')
        ->callAction(emailAction('turnOffMail'))
        ->assertNotified('Email is off');

    $after = Integration::for('microsoft');
    expect($after->settings['mail_enabled'])->toBeFalse()
        ->and($after->settings)->toEqual(array_replace($before->settings, ['mail_enabled' => false]))
        ->and($after->enabled)->toBeTrue();
});

it('prefills the single tenant when editing mail and saves through the writer', function () {
    actAsSuperAdmin();
    store();

    page()
        ->mountAction(emailAction('edit'))
        ->assertSchemaStateSet([
            'settings.mail_from_address' => null,
            'settings.mail_tenant' => TENANT,
        ])
        ->fillForm([
            'settings.mail_from_address' => ' noreply@example.com ',
            'settings.mail_from_name' => 'Website',
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Integration::for('microsoft')->settings)
        ->mail_from_address->toBe('noreply@example.com')
        ->mail_from_name->toBe('Website')
        ->mail_tenant->toBe(TENANT);
});

it('rejects an invalid sender when editing mail', function () {
    actAsSuperAdmin();
    store(['tenants' => [TENANT, OTHER_TENANT]]);

    page()
        ->mountAction(emailAction('edit'))
        ->assertSchemaStateSet(['settings.mail_tenant' => null])
        ->fillForm(['settings.mail_from_address' => 'not-an-email'])
        ->callMountedAction()
        ->assertHasActionErrors();

    expect(Integration::for('microsoft')->settings)->not->toHaveKey('mail_from_address');
});

it('warns when the default mailer bypasses the integration', function () {
    actAsSuperAdmin();
    storeWithMail(['mail_enabled' => true]);

    config(['mail.default' => 'log']);
    page()->assertSee('MAIL_MAILER is set to “log”, so the app’s emails don’t go through this integration. Set MAIL_MAILER=integrations.');

    config(['mail.default' => 'integrations']);
    page()->assertDontSee('MAIL_MAILER is set to');
});

it('labels the header actions for sign-in', function () {
    actAsSuperAdmin();
    storeWithMail();
    $integration = Integration::for('microsoft');
    $integration->credentials = ['secret_expires_at' => now()->addDays(5)->toDateString()] + $integration->credentials;
    $integration->save();

    $this->get('/integrations/microsoft')
        ->assertSee('Turn off sign-in')
        ->assertDontSee('Turn on sign-in')
        ->assertSee('Sign-in and email stop working when the secret expires.', false);
});

it('stops users who are not super admins from calling mail actions', function () {
    actAsSuperAdmin();
    storeWithMail(['mail_enabled' => true]);

    $page = page()->mountAction(emailAction('turnOffMail'));

    $this->actingAs(User::factory()->create());

    $page->callMountedAction()->assertForbidden();

    expect(Integration::for('microsoft')->settings['mail_enabled'])->toBeTrue()
        ->and($this->requests)->toBe([]);
});
