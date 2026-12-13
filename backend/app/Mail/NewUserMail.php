<?php

namespace App\Mail;

use App\Models\MailTemplate;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * "New user added": the editable welcome sent when an account is created. Its public properties
 * are the placeholders the template can use; values are HTML-escaped by Mustache.
 */
class NewUserMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'last_name', 'email', 'password_sentence', 'site_name', 'sign_in_url', 'roles'];

    public string $first_name;

    public string $last_name;

    public string $email;

    /**
     * The template's password sentence with the password filled in, or empty when there is no
     * password (Microsoft-created users, role copies). The password itself is not a placeholder.
     */
    public string $password_sentence;

    public string $site_name;

    public string $sign_in_url;

    public string $roles;

    public function __construct(User $newUser, ?string $password = null)
    {
        $this->first_name = (string) $newUser->first_name;
        $this->last_name = (string) $newUser->last_name;
        $this->email = (string) $newUser->email;
        $this->password_sentence = $this->passwordSentence($password);
        $this->site_name = self::siteName();
        $this->sign_in_url = Filament::getPanel('admin')->getLoginUrl();
        $this->roles = $newUser->getRoleNames()->sort()->implode(', ');
    }

    public static function defaultSubject(): string
    {
        return 'Welcome to {{ site_name }}';
    }

    public static function defaultBody(): string
    {
        return implode('', [
            '<p>Hi {{ first_name }},</p>',
            '<p>An account has been created for you on {{ site_name }}.</p>',
            '<p>Sign in at {{ sign_in_url }} with your Microsoft 365 account.</p>',
            '<p>{{ password_sentence }}</p>',
            '<p>Your role: {{ roles }}</p>',
        ]);
    }

    public static function defaultPasswordSentence(): string
    {
        return 'If Microsoft sign-in is unavailable, you can sign in with your email address and this password: {{ password }}';
    }

    private function passwordSentence(?string $password): string
    {
        if (blank($password)) {
            return '';
        }

        /** @var MailTemplate $template */
        $template = $this->getMailTemplate();

        // Plain text: {{ password_sentence }} escapes it once when the body is rendered.
        return (string) preg_replace_callback('/{{\s*password\s*}}/', fn (): string => $password, $template->passwordSentence());
    }
}
