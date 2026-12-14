<?php

namespace App\Mail;

use App\Models\Person;
use App\Models\User;

/** "The rota has been withdrawn". */
class RotaWithdrawnMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'rota_name', 'site_name'];

    public string $first_name;

    public string $rota_name;

    public string $site_name;

    public function __construct(User|Person $recipient, string $rotaName)
    {
        $this->first_name = (string) $recipient->first_name;
        $this->rota_name = $rotaName;
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'The {{{ rota_name }}} rota has been withdrawn';
    }

    public static function defaultBody(): string
    {
        return '<p>Hi {{ first_name }},</p><p>The {{ rota_name }} rota has been withdrawn, so please disregard the dates you were sent. You will hear from us if it is published again.</p>';
    }
}
