<?php

namespace App\Mail;

use App\Models\Person;
use App\Models\Rota;
use App\Models\User;

/** "Give your availability for the rota". */
class RotaAvailabilityRequestMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'rota_name', 'rota_url', 'site_name'];

    public string $first_name;

    public string $rota_name;

    public string $rota_url;

    public string $site_name;

    public function __construct(User|Person $recipient, Rota $rota)
    {
        $this->first_name = (string) $recipient->first_name;
        $this->rota_name = $rota->name;
        $this->rota_url = RotaMailLines::rotaUrl($rota);
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'Give your availability for {{{ rota_name }}}';
    }

    public static function defaultBody(): string
    {
        return '<p>Hi {{ first_name }},</p><p>Please say which dates you can do for the {{ rota_name }} rota. Open the calendar at {{ rota_url }}</p>';
    }
}
