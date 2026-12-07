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

        // An Email is sent without an explicit envelope: Symfony then derives the sender from the
        // forced From and keeps the header's own recipient objects, which the Graph bridge needs
        // to tell To apart from Cc/Bcc (a rebuilt envelope copied Bcc addresses into To).
        if ($message instanceof Email) {
            $message = (clone $message)->from($sender);
            $envelope = null;
        } elseif ($envelope !== null) {
            $envelope = new Envelope($sender, $envelope->getRecipients());
        }

        try {
            $sent = $this->graphTransport($config)->send($message, $envelope);
        } catch (Throwable $exception) {
            $this->record($config, [
                'mail_last_failure_at' => now(),
                'mail_last_error' => Str::limit(GraphErrorMessage::readable($exception->getMessage()), self::MAX_ERROR_LENGTH, ''),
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
        // Blank would resolve to the default mailer (this one) and recurse, as would this mailer's own name.
        $name = config('mail.fallback_mailer') ?: 'log';

        return $this->mailManager->mailer($name === self::NAME ? 'log' : $name)->getSymfonyTransport();
    }
}
