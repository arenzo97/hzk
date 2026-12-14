<?php

namespace App\Mail;

use App\Models\Person;
use App\Models\Rota;
use App\Models\User;

/** "A note about the rota": the announcement text, escaped with line breaks kept. */
class RotaAnnouncementMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'rota_name', 'section_name', 'announcement', 'rota_url', 'rota_line', 'site_name'];

    public string $first_name;

    public string $rota_name;

    public string $section_name;

    public string $announcement;

    public string $rota_url;

    public string $rota_line;

    public string $site_name;

    public function __construct(User|Person $recipient, Rota $rota, string $announcement)
    {
        $this->first_name = (string) $recipient->first_name;
        $this->rota_name = $rota->name;
        $this->section_name = $rota->section->name;
        $this->announcement = '<p>'.nl2br(e($announcement)).'</p>';
        $this->rota_url = RotaMailLines::rotaUrlFor($rota, $recipient);
        $this->rota_line = RotaMailLines::rotaLine($this->rota_url);
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'A note about the {{{ rota_name }}} rota';
    }

    public static function defaultBody(): string
    {
        return '<p>Hi {{ first_name }},</p><p>There is a note about the {{ rota_name }} rota:</p>{{{ announcement }}}{{{ rota_line }}}';
    }
}
