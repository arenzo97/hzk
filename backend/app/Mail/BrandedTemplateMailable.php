<?php

namespace App\Mail;

use App\Models\MailTemplate;
use App\Models\SiteSetting;
use Illuminate\Support\HtmlString;
use Spatie\MailTemplates\Interfaces\MailTemplateInterface;
use Spatie\MailTemplates\TemplateMailable;

/**
 * What the editable emails share: the database template, the branded HTML layout, the subject
 * known before sending, and a plain-text part. Subclasses declare PLACEHOLDERS and static
 * defaultSubject() and defaultBody().
 */
abstract class BrandedTemplateMailable extends TemplateMailable
{
    protected static $templateModelClass = MailTemplate::class;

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

    protected static function siteName(): string
    {
        return SiteSetting::current()->site_name ?: (string) config('app.name');
    }
}
