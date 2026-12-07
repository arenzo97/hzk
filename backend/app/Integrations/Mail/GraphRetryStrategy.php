<?php

namespace App\Integrations\Mail;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Retries only transient failures, for every method (sendMail is a POST). RetryableHttpClient
 * obeys a Retry-After header without any cap, so a request asking to wait longer than
 * $maxDelayMs is not retried at all: the send fails rather than holding the page.
 */
class GraphRetryStrategy extends GenericRetryStrategy
{
    /** Status 0 stands for transport errors (timeouts, connection failures). */
    public const RETRY_STATUS_CODES = [0, 429, 500, 502, 503, 504];

    public function __construct(int $delayMs, private readonly int $maxDelayMs)
    {
        parent::__construct(self::RETRY_STATUS_CODES, $delayMs, 2.0, $maxDelayMs, 0.0);
    }

    public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): ?bool
    {
        $retryAfter = $exception === null ? $this->retryAfterMs($context->getHeaders()) : null;

        if ($retryAfter !== null && $retryAfter > $this->maxDelayMs) {
            return false;
        }

        return parent::shouldRetry($context, $responseContent, $exception);
    }

    /** @param array<string, array<int, string>> $headers */
    private function retryAfterMs(array $headers): ?int
    {
        $after = $headers['retry-after'][0] ?? null;

        if ($after === null) {
            return null;
        }

        if (is_numeric($after)) {
            return (int) ($after * 1000);
        }

        $time = strtotime($after);

        return $time === false ? null : max(0, $time - time()) * 1000;
    }
}
