<?php

namespace App\Mail;

use App\Filament\Portal\Pages\Auth\AcceptInvite;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\PortalHosts;
use Filament\Facades\Filament;

/**
 * "Portal invite": sent to someone with no account yet, with a link to set a password.
 * Always sent (it has no off switch). Public properties are the template's placeholders.
 */
class PortalInviteMail extends BrandedTemplateMailable
{
    public const PLACEHOLDERS = ['first_name', 'section_name', 'invited_by', 'portal_url', 'set_password_url', 'site_name'];

    public string $first_name;

    public string $section_name;

    public string $invited_by;

    public string $portal_url;

    public string $set_password_url;

    public string $site_name;

    public function __construct(User $user, PortalSection $section, ?User $invitedBy, string $token)
    {
        $this->first_name = (string) $user->first_name;
        $this->section_name = $section->name;
        $this->invited_by = $invitedBy ? (string) $invitedBy->name : self::siteName();
        $this->portal_url = PortalHosts::homeUrl();
        $this->set_password_url = Filament::getPanel('portal')->route(AcceptInvite::ROUTE, ['token' => $token, 'email' => $user->email]);
        $this->site_name = self::siteName();
    }

    public static function defaultSubject(): string
    {
        return 'You are invited to {{ site_name }}';
    }

    public static function defaultBody(): string
    {
        return implode('', [
            '<p>Hi {{ first_name }},</p>',
            '<p>{{ invited_by }} has invited you to {{ section_name }} on the {{ site_name }} members\' portal, a private area for members to find news, files and information for their groups.</p>',
            '<p>Set your password to get started: {{ set_password_url }}</p>',
            '<p>This link lasts 7 days. After that, ask {{ invited_by }} to send a new one. Once you have set a password, you can sign in any time at {{ portal_url }}.</p>',
        ]);
    }
}
