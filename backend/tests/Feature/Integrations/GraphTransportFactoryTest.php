<?php

namespace Tests\Feature\Integrations\GraphTransportFactoryTest;

use App\Integrations\Mail\GraphTransportFactory;
use App\Integrations\Mail\MailConfig;
use LogicException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

const TENANT = '11111111-2222-3333-4444-555555555555';

beforeEach(function () {
    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    $this->requests = [];

    /** @var array<int, MockResponse> */
    $this->responses = [];

    $this->client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return array_shift($this->responses) ?? throw new LogicException("Unexpected request to {$url}");
    });
});

function token(): MockResponse
{
    return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
}

function respond(int $code, string $body = '', array $headers = []): MockResponse
{
    return new MockResponse($body, ['http_code' => $code, 'response_headers' => $headers]);
}

/** A Graph transport that answers with the given responses, in order. */
function transport(array $responses): TransportInterface
{
    test()->responses = $responses;

    $config = new MailConfig('microsoft', TENANT, 'client-123', 'super-secret', 'noreply@example.com', 'Website');

    return (new GraphTransportFactory(test()->client, delayMs: 0))->make($config);
}

function email(): Email
{
    return (new Email)
        ->from('noreply@example.com')
        ->to('someone@example.org')
        ->subject('Hello')
        ->text('Hi there');
}

it('sends to the sender mailbox', function () {
    transport([token(), respond(202)])->send(email());

    expect($this->requests)->toHaveCount(2)
        ->and($this->requests[0]['method'])->toBe('POST')
        ->and($this->requests[0]['url'])->toBe('https://login.microsoftonline.com/'.TENANT.'/oauth2/v2.0/token')
        ->and($this->requests[1]['method'])->toBe('POST')
        ->and($this->requests[1]['url'])->toBe('https://graph.microsoft.com/v1.0/users/noreply@example.com/sendMail')
        ->and($this->requests[1]['options']['headers'])->toContain('Authorization: Bearer t');
});

it('retries transient errors and then succeeds', function () {
    transport([token(), respond(503), respond(202)])->send(email());

    expect($this->requests)->toHaveCount(3);
});

it('gives up after three retries', function () {
    $transport = transport([token(), respond(503), respond(503), respond(503), respond(503)]);

    expect(fn () => $transport->send(email()))->toThrow(HttpTransportException::class)
        ->and($this->requests)->toHaveCount(5);
});

it('retries 429s and timeouts', function () {
    transport([
        token(),
        respond(429, '', ['Retry-After' => '0']),
        new MockResponse('', ['error' => 'timeout']),
        respond(202),
    ])->send(email());

    expect($this->requests)->toHaveCount(4);
});

it('retries 500, 502 and 504', function () {
    transport([token(), respond(500), respond(502), respond(504), respond(202)])->send(email());

    expect($this->requests)->toHaveCount(5);
});

it('gives up when asked to wait longer than the cap', function () {
    $transport = transport([token(), respond(429, '', ['Retry-After' => '30'])]);

    expect(fn () => $transport->send(email()))->toThrow(HttpTransportException::class)
        ->and($this->requests)->toHaveCount(2);
});

it('does not retry a permanent error', function (int $code, string $error) {
    $transport = transport([token(), respond($code, json_encode(['error' => ['code' => $error]]))]);

    expect(fn () => $transport->send(email()))->toThrow(HttpTransportException::class, $error)
        ->and($this->requests)->toHaveCount(2);
})->with([
    'access denied' => [403, 'ErrorAccessDenied'],
    'invalid recipients' => [400, 'ErrorInvalidRecipients'],
    'invalid token' => [401, 'InvalidAuthenticationToken'],
]);

it('retries the token request', function () {
    transport([respond(503), token(), respond(202)])->send(email());

    expect($this->requests)->toHaveCount(3);
});

it('uses the spec delays in the default factory', function () {
    expect(GraphTransportFactory::MAX_RETRIES)->toBe(3)
        ->and(GraphTransportFactory::DEFAULT_DELAY_MS)->toBe(500)
        ->and(GraphTransportFactory::MAX_DELAY_MS)->toBe(5000)
        ->and(GraphTransportFactory::TIMEOUT_SECONDS)->toBe(5.0)
        ->and(app(GraphTransportFactory::class))->toBeInstanceOf(GraphTransportFactory::class)
        ->toBe(app(GraphTransportFactory::class));
});
