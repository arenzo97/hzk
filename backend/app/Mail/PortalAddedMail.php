<?php

namespace App\Mail;

use App\Models\PortalSection;
use App\Models\User;
use App\Portal\PortalHosts;

/**
 * "Added to a portal section": sent to someone who already has an account. Always sent.
 */
class PortalAddedMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'section_name', 'portal_url', 'site_name'];

    public string $first_name;

    public string $section_name;

    public string $portal_url;

    public string $site_name;

    public function __construct(User $user, PortalSection $section)
    {
        $this->first_name = (string) $user->first_name;
        $this->section_name = $section->name;
        $this->portal_url = PortalHosts::homeUrl();
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'You have been added to {{ section_name }}';
    }

    public static function defaultBody(): string
    {
        return implode('', [
            '<p>Hi {{ first_name }},</p>',
            '<p>You have been added to {{ section_name }} on the {{ site_name }} members\' portal, a private area for members to find news, files and information for their groups.</p>',
            '<p>Sign in at {{ portal_url }} with the account you already use.</p>',
        ]);
    }
}
