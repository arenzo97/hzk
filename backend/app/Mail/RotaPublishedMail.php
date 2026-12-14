<?php

namespace App\Mail;

use App\Models\Person;
use App\Models\Rota;
use App\Models\User;

/** "You are on the rota": lists the person's future dates. */
class RotaPublishedMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'rota_name', 'section_name', 'details', 'announcement', 'share_line', 'rota_url', 'rota_line', 'site_name'];

    public string $first_name;

    public string $rota_name;

    public string $details;

    public string $announcement;

    public string $share_line;

    public string $rota_url;

    public string $rota_line;

    public string $section_name;

    public string $site_name;

    /** @param  list<string>  $lines */
    public function __construct(User|Person $recipient, Rota $rota, array $lines, ?string $shareUrl = null, ?string $announcement = null)
    {
        $this->first_name = (string) $recipient->first_name;
        $this->rota_name = $rota->name;
        $this->details = RotaMailLines::html($lines);
        $this->announcement = $announcement === null ? '' : '<p>'.nl2br(e($announcement)).'</p>';
        $this->share_line = RotaMailLines::shareLine($shareUrl);
        $this->section_name = $rota->section->name;
        $this->rota_url = RotaMailLines::rotaUrlFor($rota, $recipient);
        $this->rota_line = RotaMailLines::rotaLine($this->rota_url);
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return "You're on the {{{ rota_name }}} rota for {{{ section_name }}}";
    }

    public static function defaultBody(): string
    {
        return '<p>Hi {{ first_name }},</p><p>The {{ rota_name }} rota has been published. You are down for:</p>{{{ details }}}{{{ announcement }}}{{{ rota_line }}}{{{ share_line }}}';
    }
}
