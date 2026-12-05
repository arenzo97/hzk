<?php

namespace App\Integrations\Mail;

/**
 * Everything a transport needs to send through a mail integration, read from its stored row.
 */
final readonly class MailConfig
{
    public function __construct(
        public string $integrationKey,
        public string $tenantId,
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        public string $fromAddress,
        public ?string $fromName,
    ) {}

    /** Changes whenever a value that affects how mail is sent changes; used to reuse transports. */
    public function fingerprint(): string
    {
        return hash('sha256', implode("\0", [
            $this->integrationKey,
            $this->tenantId,
            $this->clientId,
            $this->clientSecret,
            $this->fromAddress,
        ]));
    }
}
