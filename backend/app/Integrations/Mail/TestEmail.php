<?php

namespace App\Integrations\Mail;

use App\Models\SiteSetting;
use Symfony\Component\Mime\Email;

/**
 * The message sent by "Send test email" and "Turn on email" on an integration's page.
 */
final class TestEmail
{
    public static function toSymfony(string $to, MailConfig $config): Email
    {
        $site = SiteSetting::current()->site_name ?: config('app.name');

        return (new Email)
            ->to($to)
            ->subject('Test email from '.$site)
            ->text(implode("\n\n", [
                'This is a test email from '.$site.'.',
                'Email is working: it was sent through Microsoft 365 from '.$config->fromAddress.'.',
                'You can ignore this message.',
            ]));
    }
}
