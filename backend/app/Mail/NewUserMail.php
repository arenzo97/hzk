<?php

namespace App\Mail;

use App\Models\MailTemplate;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\HtmlString;
use Spatie\MailTemplates\Interfaces\MailTemplateInterface;
use Spatie\MailTemplates\TemplateMailable;

/**
 * "New user added": the editable welcome sent when an account is created. Its public properties
 * are the placeholders the template can use; values are HTML-escaped by Mustache.
 */
class NewUserMail extends TemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'last_name', 'email', 'password_sentence', 'site_name', 'sign_in_url', 'roles'];

    protected static $templateModelClass = MailTemplate::class;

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

    /** Sets the subject up front, so it is known before sending (and testable with hasSubject()). */
    public function build(): static
    {
        $this->subject($this->getMailTemplateRenderer()->renderSubject($this->buildViewData()));

        return $this;
    }

    public function getHtmlLayout(): string
    {
        return <<<'HTML'
            <!doctype html>
            <html>
            <body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
              <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
                <h1 style="margin:0 0 16px;font-size:20px;">{{ site_name }}</h1>
                <div style="font-size:15px;line-height:1.5;overflow-wrap:anywhere;">{{{ body }}}</div>
                <p style="margin:24px 0 0;font-size:12px;color:#6b7280;">Sent by {{ site_name }}</p>
              </div>
            </body>
            </html>
            HTML;
    }

    protected function resolveTemplateModel(): MailTemplateInterface
    {
        return $this->mailTemplate = MailTemplate::findOrCreateFor(static::class);
    }

    /** Adds a plain-text part (the HTML without tags) when the template has none. */
    protected function buildView()
    {
        $view = parent::buildView();

        if (trim((string) ($view['text'] ?? '')) === '') {
            $text = html_entity_decode(strip_tags(preg_replace('/<\/(p|div|h1|li)>|<br\s*\/?>/i', "$0\n", (string) $view['html'])), ENT_QUOTES | ENT_HTML5);
            $view['text'] = new HtmlString(trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n\s*\n+/", "\n\n", $text))));
        }

        return $view;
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

    private static function siteName(): string
    {
        return SiteSetting::current()->site_name ?: (string) config('app.name');
    }
}
