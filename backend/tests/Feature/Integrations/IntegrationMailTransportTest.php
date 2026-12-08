<?php

namespace Tests\Feature\Integrations\IntegrationMailTransportTest;

use App\Integrations\IntegrationSettingsWriter;
use App\Integrations\Mail\GraphTransportFactory;
use App\Models\Integration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

const TENANT = '11111111-2222-3333-4444-555555555555';

beforeEach(function () {
    config(['mail.default' => 'integrations', 'mail.fallback_mailer' => 'array']);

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

function token(): MockResponse
{
    return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
}

function respond(int $code, string $body = ''): MockResponse
{
    return new MockResponse($body, ['http_code' => $code]);
}

function setUpMail(array $settings = [], bool $enabled = true, string $secret = 'super-secret'): void
{
    app(IntegrationSettingsWriter::class)->save('microsoft', [
        'enabled' => $enabled,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => $secret],
        'settings' => array_replace([
            'tenants' => [TENANT],
            'domains' => ['example.com'],
            'auto_register' => false,
            'mail_from_address' => 'noreply@example.com',
            'mail_from_name' => 'Website',
            'mail_enabled' => true,
        ], $settings),
    ]);
}

function send(): void
{
    Mail::raw('hi', fn ($message) => $message->to('a@example.com')->from('someone@else.com')->subject('Hello'));
}

/** Sends, swallowing the transport failure the test is set up to cause. */
function sendExpectingFailure(): void
{
    try {
        send();
    } catch (TransportExceptionInterface) {
    }
}

function fallbackMessages(): int
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
}

/** @return array<string, mixed> */
function sentPayload(): array
{
    $sendMail = array_values(array_filter(test()->requests, fn (array $request): bool => str_ends_with($request['url'], '/sendMail')));

    return json_decode($sendMail[array_key_last($sendMail)]['options']['body'], true);
}

function tokenRequests(): array
{
    return array_filter(test()->requests, fn (array $request): bool => str_contains($request['url'], '/oauth2/'));
}

it('sends through graph when mail is usable', function () {
    setUpMail();
    $this->responses = [token(), respond(202)];

    send();

    $message = sentPayload()['message'];
    expect($this->requests[1]['url'])->toBe('https://graph.microsoft.com/v1.0/users/noreply@example.com/sendMail')
        ->and($message['from']['emailAddress'])->toMatchArray(['address' => 'noreply@example.com', 'name' => 'Website'])
        ->and($message['toRecipients'][0]['emailAddress']['address'])->toBe('a@example.com')
        ->and(Integration::for('microsoft')->mail_last_success_at)->not->toBeNull()
        ->and(fallbackMessages())->toBe(0);
});

it('uses the fallback when mail is off', function () {
    setUpMail(['mail_enabled' => false]);

    send();

    expect($this->requests)->toBe([])
        ->and(fallbackMessages())->toBe(1)
        ->and(Integration::for('microsoft')->mail_last_success_at)->toBeNull();
});

it('uses the fallback when nothing is set up', function () {
    send();

    expect($this->requests)->toBe([])
        ->and(fallbackMessages())->toBe(1);
});

it('uses the fallback when credentials are unreadable', function () {
    setUpMail();
    DB::table('integrations')->where('key', 'microsoft')->update(['credentials' => 'not-decryptable']);

    send();

    expect($this->requests)->toBe([])
        ->and(fallbackMessages())->toBe(1);
});

it('uses the log when the fallback points at itself', function () {
    config(['mail.fallback_mailer' => 'integrations']);

    send();

    expect($this->requests)->toBe([]);
});

it('does not copy cc and bcc into to', function () {
    setUpMail();
    $this->responses = [token(), respond(202)];

    Mail::raw('hi', fn ($message) => $message->to('a@example.com')->cc('c@example.com')->bcc('secret@example.com')->subject('Hello'));

    $message = sentPayload()['message'];
    $addresses = fn (string $key): array => array_map(fn (array $recipient): string => $recipient['emailAddress']['address'], $message[$key] ?? []);
    expect($addresses('toRecipients'))->toBe(['a@example.com'])
        ->and($addresses('ccRecipients'))->toBe(['c@example.com'])
        ->and($addresses('bccRecipients'))->toBe(['secret@example.com'])
        ->and($this->requests[1]['url'])->toEndWith('/users/noreply@example.com/sendMail');
});

it('uses the log when the fallback is blank or null', function (?string $fallback) {
    config(['mail.fallback_mailer' => $fallback]);

    send();

    expect($this->requests)->toBe([]);
})->with([null, '']);

it('keeps sending mail when sign-in is off', function () {
    setUpMail(enabled: false);
    $this->responses = [token(), respond(202)];

    send();

    expect($this->requests)->toHaveCount(2)
        ->and(fallbackMessages())->toBe(0);
});

it('records the failure after retries', function () {
    setUpMail();
    $this->responses = [token(), respond(403, json_encode(['error' => ['code' => 'ErrorAccessDenied', 'message' => str_repeat('x', 1000)]]))];

    expect(fn () => send())->toThrow(TransportException::class);

    $integration = Integration::for('microsoft');
    expect($integration->mail_last_failure_at)->not->toBeNull()
        ->and($integration->mail_last_error)->toContain('ErrorAccessDenied')
        ->and(mb_strlen($integration->mail_last_error))->toBeLessThanOrEqual(500)
        ->and($integration->mail_last_success_at)->toBeNull();
});

it('stores the failure as a readable message', function () {
    setUpMail();
    $this->responses = [token(), respond(403, json_encode(['error' => [
        'code' => 'ErrorAccessDenied',
        'message' => 'Access is denied.',
        'innererror' => ['internalexception' => ['message' => 'The application has no Mail.Send permission.']],
    ]]))];

    sendExpectingFailure();

    expect(Integration::for('microsoft')->mail_last_error)->toBe('ErrorAccessDenied: The application has no Mail.Send permission.');
});

it('keeps the failure history after a later success', function () {
    setUpMail();
    Carbon::setTestNow('2026-12-05 14:02:00');
    $this->responses = [token(), respond(403, '{"error":{"code":"ErrorAccessDenied"}}')];

    sendExpectingFailure();

    Carbon::setTestNow('2026-12-05 14:10:00');
    $this->responses = [respond(202)];
    send();

    $integration = Integration::for('microsoft');
    expect($integration->mail_last_failure_at->format('Y-m-d H:i:s'))->toBe('2026-12-05 14:02:00')
        ->and($integration->mail_last_success_at->format('Y-m-d H:i:s'))->toBe('2026-12-05 14:10:00')
        ->and($integration->mail_last_error)->toContain('ErrorAccessDenied');
});

it('keeps the mail status through a settings save', function () {
    setUpMail();
    $this->responses = [token(), respond(202)];
    send();

    app(IntegrationSettingsWriter::class)->save('microsoft', ['settings' => ['mail_from_name' => 'Renamed']]);

    expect(Integration::for('microsoft')->mail_last_success_at)->not->toBeNull();
});

it('builds a new graph transport for new credentials', function () {
    setUpMail();
    $this->responses = [token(), respond(202), respond(202)];

    send();
    send();

    expect(tokenRequests())->toHaveCount(1);

    setUpMail(secret: 'new-secret');
    $this->responses = [token(), respond(202)];
    send();

    expect(tokenRequests())->toHaveCount(2);
});
