<?php

namespace App\Mail;

use App\Models\Person;
use App\Models\Rota;
use App\Models\User;

/** "Your rota dates have changed": lists what was added and removed for this person. */
class RotaChangedMail extends BrandedTemplateMailable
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

    /** @param  list<string>  $added
     *  @param  list<string>  $removed */
    public function __construct(User|Person $recipient, Rota $rota, array $added, array $removed, ?string $shareUrl = null, ?string $announcement = null)
    {
        $this->first_name = (string) $recipient->first_name;
        $this->rota_name = $rota->name;
        $this->details = ($added ? '<p>You have been added to:</p>'.RotaMailLines::html($added) : '')
            .($removed ? '<p>You have been removed from:</p>'.RotaMailLines::html($removed) : '');
        $this->announcement = $announcement === null ? '' : '<p>'.nl2br(e($announcement)).'</p>';
        $this->share_line = RotaMailLines::shareLine($shareUrl);
        $this->section_name = $rota->section->name;
        $this->rota_url = RotaMailLines::rotaUrlFor($rota, $recipient);
        $this->rota_line = RotaMailLines::rotaLine($this->rota_url);
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'Changes to the {{{ rota_name }}} rota';
    }

    public static function defaultBody(): string
    {
        return '<p>Hi {{ first_name }},</p><p>The {{ rota_name }} rota has changed.</p>{{{ details }}}{{{ announcement }}}{{{ rota_line }}}{{{ share_line }}}';
    }
}
