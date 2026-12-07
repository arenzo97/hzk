<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Mail\GraphTransportFactory;
use App\Integrations\Mail\MailConfig;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class GraphTransportFactoryTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';

    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    private function token(): MockResponse
    {
        return new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 3600]), ['http_code' => 200]);
    }

    private function respond(int $code, string $body = '', array $headers = []): MockResponse
    {
        return new MockResponse($body, ['http_code' => $code, 'response_headers' => $headers]);
    }

    /** @param array<int, MockResponse> $responses */
    private function factory(array $responses): GraphTransportFactory
    {
        $this->requests = [];

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? throw new \LogicException("Unexpected request to {$url}");
        });

        return new GraphTransportFactory($client, delayMs: 0);
    }

    private function config(): MailConfig
    {
        return new MailConfig('microsoft', self::TENANT, 'client-123', 'super-secret', 'noreply@example.com', 'Website');
    }

    private function email(): Email
    {
        return (new Email)
            ->from('noreply@example.com')
            ->to('someone@example.org')
            ->subject('Hello')
            ->text('Hi there');
    }

    public function test_sends_to_the_sender_mailbox(): void
    {
        $transport = $this->factory([$this->token(), $this->respond(202)])->make($this->config());

        $transport->send($this->email());

        $this->assertCount(2, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token', $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[1]['method']);
        $this->assertSame('https://graph.microsoft.com/v1.0/users/noreply@example.com/sendMail', $this->requests[1]['url']);
        $this->assertContains('Authorization: Bearer t', $this->requests[1]['options']['headers']);
    }

    public function test_retries_transient_errors_then_succeeds(): void
    {
        $transport = $this->factory([$this->token(), $this->respond(503), $this->respond(202)])->make($this->config());

        $transport->send($this->email());

        $this->assertCount(3, $this->requests);
    }

    public function test_gives_up_after_three_retries(): void
    {
        $transport = $this->factory([
            $this->token(),
            $this->respond(503), $this->respond(503), $this->respond(503), $this->respond(503),
        ])->make($this->config());

        try {
            $transport->send($this->email());
            $this->fail('Expected the send to fail.');
        } catch (HttpTransportException) {
        }

        $this->assertCount(5, $this->requests);
    }

    public function test_retries_429_and_timeouts(): void
    {
        $transport = $this->factory([
            $this->token(),
            $this->respond(429, '', ['Retry-After' => '0']),
            new MockResponse('', ['error' => 'timeout']),
            $this->respond(202),
        ])->make($this->config());

        $transport->send($this->email());

        $this->assertCount(4, $this->requests);
    }

    public function test_retries_500_502_and_504(): void
    {
        $transport = $this->factory([
            $this->token(), $this->respond(500), $this->respond(502), $this->respond(504), $this->respond(202),
        ])->make($this->config());

        $transport->send($this->email());

        $this->assertCount(5, $this->requests);
    }

    public function test_gives_up_when_asked_to_wait_longer_than_the_cap(): void
    {
        $transport = $this->factory([$this->token(), $this->respond(429, '', ['Retry-After' => '30'])])->make($this->config());

        try {
            $transport->send($this->email());
            $this->fail('Expected the send to fail.');
        } catch (HttpTransportException) {
        }

        $this->assertCount(2, $this->requests);
    }

    public function test_does_not_retry_permanent_errors(): void
    {
        foreach ([403 => 'ErrorAccessDenied', 400 => 'ErrorInvalidRecipients', 401 => 'InvalidAuthenticationToken'] as $code => $error) {
            $transport = $this->factory([$this->token(), $this->respond($code, json_encode(['error' => ['code' => $error]]))])->make($this->config());

            try {
                $transport->send($this->email());
                $this->fail("Expected the send to fail on {$code}.");
            } catch (HttpTransportException $e) {
                $this->assertStringContainsString($error, $e->getMessage());
            }

            $this->assertCount(2, $this->requests, "A {$code} must not be retried.");
        }
    }

    public function test_retries_the_token_request(): void
    {
        $transport = $this->factory([$this->respond(503), $this->token(), $this->respond(202)])->make($this->config());

        $transport->send($this->email());

        $this->assertCount(3, $this->requests);
    }

    public function test_default_factory_uses_the_spec_delays(): void
    {
        $this->assertSame(3, GraphTransportFactory::MAX_RETRIES);
        $this->assertSame(500, GraphTransportFactory::DEFAULT_DELAY_MS);
        $this->assertSame(5000, GraphTransportFactory::MAX_DELAY_MS);
        $this->assertSame(5.0, GraphTransportFactory::TIMEOUT_SECONDS);
        $this->assertInstanceOf(GraphTransportFactory::class, app(GraphTransportFactory::class));
        $this->assertSame(app(GraphTransportFactory::class), app(GraphTransportFactory::class));
    }
}
