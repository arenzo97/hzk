<?php

namespace App\Integrations\Mail;

use App\Integrations\IntegrationRegistry;
use App\Models\Integration;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The `integrations` mail driver. Decides per message: when a mail integration is set up and
 * switched on, the message goes out through it (today Microsoft Graph); otherwise it is handed
 * to the fallback mailer (`mail.fallback_mailer`, `log` by default). Reading the integration at
 * send time means switching email on or off takes effect at once, in web requests, artisan
 * commands and long-running workers alike.
 */
class IntegrationMailTransport extends AbstractTransport
{
    public const NAME = 'integrations';

    public const MAX_ERROR_LENGTH = 500;

    /** @var array<string, TransportInterface> Graph transports by MailConfig fingerprint, so tokens are reused. */
    private array $graphTransports = [];

    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly GraphTransportFactory $factory,
        private readonly MailManager $mailManager,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return self::NAME;
    }

    protected function doSend(SentMessage $message): void
    {
        $config = $this->registry->usableMailConfig();

        if ($config === null) {
            $this->fallback()->send($message->getOriginalMessage(), $message->getEnvelope());

            return;
        }

        $this->sendThroughGraph($message->getOriginalMessage(), $config, $message->getEnvelope());
    }

    /**
     * Sends through the integration's Graph mailbox, as its configured sender, and records the
     * outcome on the integration's row. Failures are rethrown after recording.
     *
     * @throws TransportExceptionInterface
     */
    public function sendThroughGraph(RawMessage $message, MailConfig $config, ?Envelope $envelope = null): ?SentMessage
    {
        $sender = new Address($config->fromAddress, $config->fromName ?? '');

        if ($message instanceof Email) {
            $message = (clone $message)->from($sender);
        }

        $recipients = $envelope?->getRecipients() ?? ($message instanceof Email ? [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] : []);

        try {
            $sent = $this->graphTransport($config)->send($message, new Envelope($sender, $recipients));
        } catch (Throwable $exception) {
            $this->record($config, [
                'mail_last_failure_at' => now(),
                'mail_last_error' => Str::limit($exception->getMessage(), self::MAX_ERROR_LENGTH, ''),
            ]);

            throw $exception;
        }

        $this->record($config, ['mail_last_success_at' => now()]);

        return $sent;
    }

    private function graphTransport(MailConfig $config): TransportInterface
    {
        return $this->graphTransports[$config->fingerprint()] ??= $this->factory->make($config);
    }

    /** Written straight to the status columns, so it never goes through (or clobbers) a settings save. */
    private function record(MailConfig $config, array $values): void
    {
        Integration::query()->where('key', $config->integrationKey)->update($values);
    }

    private function fallback(): TransportInterface
    {
        $name = config('mail.fallback_mailer', 'log');

        return $this->mailManager->mailer($name === self::NAME ? 'log' : $name)->getSymfonyTransport();
    }
}
