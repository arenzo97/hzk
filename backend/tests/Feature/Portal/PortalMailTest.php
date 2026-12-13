<?php

namespace Tests\Feature\Portal\PortalMailTest;

use App\Mail\PortalAddedMail;
use App\Mail\PortalInviteMail;
use App\Models\PortalSection;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    SiteSetting::current()->update(['site_name' => 'Example Site']);
    $this->section = PortalSection::factory()->create(['name' => 'Choir']);
    $this->inviter = User::factory()->create(['first_name' => 'Ina', 'last_name' => 'Viter']);
});

it('fills and escapes the invite placeholders', function () {
    $user = User::factory()->create(['first_name' => '<b>x</b>', 'email' => 'a@example.com']);

    $mail = (new PortalInviteMail($user, $this->section, $this->inviter, 'tok123'))->build();
    $html = $mail->render();

    expect($html)->toContain('&lt;b&gt;x&lt;/b&gt;')->not->toContain('<b>x</b>')
        ->toContain('Choir')
        ->toContain('Ina Viter')
        ->toContain('http://portal.hzk.test/invite/tok123?email=a%40example.com')
        ->toContain('7 days')
        ->and($mail->hasSubject('You are invited to Example Site'))->toBeTrue();
});

it('fills the added placeholders and has a plain-text part', function () {
    $user = User::factory()->create(['first_name' => 'Ana']);

    Mail::mailer('array')->to($user->email)->send(new PortalAddedMail($user, $this->section));
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    expect((string) $message->getHtmlBody())->toContain('Hi Ana')->toContain('Choir')->toContain('portal.hzk.test')
        ->and((string) $message->getTextBody())->toContain('Choir')->not->toContain('<p>');
});

it('declares its placeholders', function () {
    expect(PortalInviteMail::PLACEHOLDERS)->toBe(['first_name', 'section_name', 'invited_by', 'portal_url', 'set_password_url', 'site_name'])
        ->and(PortalAddedMail::PLACEHOLDERS)->toBe(['first_name', 'section_name', 'portal_url', 'site_name']);
});
