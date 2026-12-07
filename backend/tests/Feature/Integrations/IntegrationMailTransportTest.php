<?php

namespace Tests\Feature\Integrations;

use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Mail\GraphTransportFactory;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\TestCase;

class IntegrationMailTransportTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<int, MockResponse> */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'integrations', 'mail.fallback_mailer' => 'array']);

        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($this->responses) ?? throw new \LogicException("Unexpected request to {$url}");
        });

        $this->app->instance(GraphTransportFactory::class, new GraphTransportFactory($client, delayMs: 0));
    }

    private function token(): MockResponse
    {
        return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
    }

    private function respond(int $code, string $body = ''): MockResponse
    {
        return new MockResponse($body, ['http_code' => $code]);
    }

    private function setUpMail(array $settings = [], bool $enabled = true, string $secret = 'super-secret'): void
    {
        app(IntegrationSettingsWriter::class)->save('microsoft', [
            'enabled' => $enabled,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => $secret],
            'settings' => array_replace([
                'tenants' => [self::TENANT],
                'domains' => ['example.com'],
                'auto_register' => false,
                'mail_from_address' => 'noreply@example.com',
                'mail_from_name' => 'Website',
                'mail_enabled' => true,
            ], $settings),
        ]);
    }

    private function send(): void
    {
        Mail::raw('hi', fn ($message) => $message->to('a@example.com')->from('someone@else.com')->subject('Hello'));
    }

    private function fallbackMessages(): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    }

    /** @return array<string, mixed> */
    private function sentPayload(): array
    {
        $sendMail = array_values(array_filter($this->requests, fn (array $request): bool => str_ends_with($request['url'], '/sendMail')));

        return json_decode($sendMail[array_key_last($sendMail)]['options']['body'], true);
    }

    public function test_sends_through_graph_when_mail_is_usable(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(202)];

        $this->send();

        $this->assertSame('https://graph.microsoft.com/v1.0/users/noreply@example.com/sendMail', $this->requests[1]['url']);
        $from = $this->sentPayload()['message']['from']['emailAddress'];
        $this->assertSame('noreply@example.com', $from['address']);
        $this->assertSame('Website', $from['name']);
        $this->assertSame('a@example.com', $this->sentPayload()['message']['toRecipients'][0]['emailAddress']['address']);
        $this->assertNotNull(Integration::for('microsoft')->mail_last_success_at);
        $this->assertSame(0, $this->fallbackMessages());
    }

    public function test_uses_the_fallback_when_mail_is_off(): void
    {
        $this->setUpMail(['mail_enabled' => false]);

        $this->send();

        $this->assertSame([], $this->requests);
        $this->assertSame(1, $this->fallbackMessages());
        $this->assertNull(Integration::for('microsoft')->mail_last_success_at);
    }

    public function test_uses_the_fallback_when_nothing_is_set_up(): void
    {
        $this->send();

        $this->assertSame([], $this->requests);
        $this->assertSame(1, $this->fallbackMessages());
    }

    public function test_uses_the_fallback_when_credentials_are_unreadable(): void
    {
        $this->setUpMail();
        DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

        $this->send();

        $this->assertSame([], $this->requests);
        $this->assertSame(1, $this->fallbackMessages());
    }

    public function test_fallback_pointing_at_itself_uses_log(): void
    {
        config(['mail.fallback_mailer' => 'integrations']);

        $this->send();

        $this->assertSame([], $this->requests);
    }

    public function test_cc_and_bcc_are_not_copied_into_to(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(202)];

        Mail::raw('hi', fn ($message) => $message->to('a@example.com')->cc('c@example.com')->bcc('secret@example.com')->subject('Hello'));

        $message = $this->sentPayload()['message'];
        $addresses = fn (string $key): array => array_map(fn (array $recipient): string => $recipient['emailAddress']['address'], $message[$key] ?? []);
        $this->assertSame(['a@example.com'], $addresses('toRecipients'));
        $this->assertSame(['c@example.com'], $addresses('ccRecipients'));
        $this->assertSame(['secret@example.com'], $addresses('bccRecipients'));
        $this->assertStringEndsWith('/users/noreply@example.com/sendMail', $this->requests[1]['url']);
    }

    public function test_blank_or_null_fallback_uses_log(): void
    {
        foreach ([null, ''] as $fallback) {
            config(['mail.fallback_mailer' => $fallback]);

            $this->send();
        }

        $this->assertSame([], $this->requests);
    }

    public function test_sign_in_off_does_not_stop_mail(): void
    {
        $this->setUpMail(enabled: false);
        $this->responses = [$this->token(), $this->respond(202)];

        $this->send();

        $this->assertCount(2, $this->requests);
        $this->assertSame(0, $this->fallbackMessages());
    }

    public function test_records_failure_after_retries(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(403, json_encode(['error' => ['code' => 'ErrorAccessDenied', 'message' => str_repeat('x', 1000)]]))];

        try {
            $this->send();
            $this->fail('Expected the send to fail.');
        } catch (TransportExceptionInterface) {
        }

        $integration = Integration::for('microsoft');
        $this->assertNotNull($integration->mail_last_failure_at);
        $this->assertStringContainsString('ErrorAccessDenied', $integration->mail_last_error);
        $this->assertLessThanOrEqual(500, mb_strlen($integration->mail_last_error));
        $this->assertNull($integration->mail_last_success_at);
    }

    public function test_failure_is_stored_as_a_readable_message(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(403, json_encode(['error' => [
            'code' => 'ErrorAccessDenied',
            'message' => 'Access is denied.',
            'innererror' => ['internalexception' => ['message' => 'The application has no Mail.Send permission.']],
        ]]))];

        try {
            $this->send();
        } catch (TransportExceptionInterface) {
        }

        $this->assertSame('ErrorAccessDenied: The application has no Mail.Send permission.', Integration::for('microsoft')->mail_last_error);
    }

    public function test_success_after_failure_keeps_failure_history(): void
    {
        $this->setUpMail();
        Carbon::setTestNow('2026-12-05 14:02:00');
        $this->responses = [$this->token(), $this->respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

        try {
            $this->send();
        } catch (TransportExceptionInterface) {
        }

        Carbon::setTestNow('2026-12-05 14:10:00');
        $this->responses = [$this->respond(202)];
        $this->send();

        $integration = Integration::for('microsoft');
        $this->assertSame('2026-12-05 14:02:00', $integration->mail_last_failure_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 14:10:00', $integration->mail_last_success_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('ErrorAccessDenied', $integration->mail_last_error);
    }

    public function test_status_survives_a_settings_save(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(202)];
        $this->send();

        app(IntegrationSettingsWriter::class)->save('microsoft', ['settings' => ['mail_from_name' => 'Renamed']]);

        $this->assertNotNull(Integration::for('microsoft')->mail_last_success_at);
    }

    public function test_new_credentials_build_a_new_graph_transport(): void
    {
        $this->setUpMail();
        $this->responses = [$this->token(), $this->respond(202), $this->respond(202)];

        $this->send();
        $this->send();

        $this->assertCount(1, array_filter($this->requests, fn (array $request): bool => str_contains($request['url'], '/oauth2/')));

        $this->setUpMail(secret: 'new-secret');
        $this->responses = [$this->token(), $this->respond(202)];
        $this->send();

        $this->assertCount(2, array_filter($this->requests, fn (array $request): bool => str_contains($request['url'], '/oauth2/')));
    }
}
