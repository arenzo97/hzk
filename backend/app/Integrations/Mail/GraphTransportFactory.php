<?php

namespace App\Integrations\Mail;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\Mailer\Bridge\MicrosoftGraph\TokenManager;
use Symfony\Component\Mailer\Bridge\MicrosoftGraph\Transport\MicrosoftGraphApiTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds Symfony's Microsoft Graph transport for a mail integration, with retries on transient
 * failures: 3 retries after 0.5s, 1s and 2s, each attempt timing out after 5s. The token request
 * and sendMail share the same retrying client.
 */
class GraphTransportFactory
{
    public const MAX_RETRIES = 3;

    public const DEFAULT_DELAY_MS = 500;

    public const MAX_DELAY_MS = 5000;

    public const TIMEOUT_SECONDS = 5.0;

    private const GRAPH_ENDPOINT = 'graph.microsoft.com';

    private const AUTH_ENDPOINT = 'login.microsoftonline.com';

    public function __construct(
        private readonly ?HttpClientInterface $client = null,
        private readonly int $delayMs = self::DEFAULT_DELAY_MS,
    ) {}

    public function make(MailConfig $config): MicrosoftGraphApiTransport
    {
        $client = new RetryableHttpClient(
            ($this->client ?? HttpClient::create())->withOptions(['timeout' => self::TIMEOUT_SECONDS]),
            new GraphRetryStrategy($this->delayMs, self::MAX_DELAY_MS),
            self::MAX_RETRIES,
        );

        $tokenManager = new TokenManager(
            self::GRAPH_ENDPOINT,
            self::AUTH_ENDPOINT,
            $config->tenantId,
            $config->clientId,
            $config->clientSecret,
            $client,
        );

        return new MicrosoftGraphApiTransport(self::GRAPH_ENDPOINT, $tokenManager, false, $client);
    }
}
