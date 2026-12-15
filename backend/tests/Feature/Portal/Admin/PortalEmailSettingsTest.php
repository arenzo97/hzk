<?php

use App\Filament\Pages\PortalEmailSettings;
use App\Mail\PortalAddedMail;
use App\Mail\PortalInviteMail;
use App\Models\MailTemplate;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsPortalEmailAdmin(bool $withPermission = true): User
{
    $role = Role::create(['name' => 'portal-manager']);

    if ($withPermission) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View:PortalEmailSettings', 'guard_name' => 'web']));
    }

    $user = User::factory()->create(['email' => 'admin@example.com']);
    $user->assignRole($role);
    test()->actingAs($user);

    return $user;
}

it('saves the subject and body of both emails', function () {
    actAsPortalEmailAdmin();

    Livewire::test(PortalEmailSettings::class)
        ->fillForm([
            'invite_subject' => 'Join {{ site_name }}',
            'invite_html_template' => '<p>Hi {{ first_name }} {{ set_password_url }}</p>',
            'added_subject' => 'Welcome to {{ section_name }}',
            'added_html_template' => '<p>Hi {{ first_name }}</p>',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $invite = MailTemplate::findOrCreateFor(PortalInviteMail::class);
    $added = MailTemplate::findOrCreateFor(PortalAddedMail::class);

    expect($invite->subject)->toBe('Join {{ site_name }}')
        ->and($invite->html_template)->toContain('{{ set_password_url }}')
        ->and($added->subject)->toBe('Welcome to {{ section_name }}');
});

it('rejects an unknown placeholder', function () {
    actAsPortalEmailAdmin();

    Livewire::test(PortalEmailSettings::class)
        ->fillForm(['invite_subject' => 'Hello {{ nope }}', 'added_subject' => 'Hi {{ set_password_url }}'])
        ->call('save')
        ->assertHasFormErrors(['invite_subject', 'added_subject']);
});

it('has no enabled toggle', function () {
    actAsPortalEmailAdmin();

    $page = Livewire::test(PortalEmailSettings::class)->instance();
    $names = collect($page->form->getFlatComponents())->map(fn ($c) => method_exists($c, 'getName') ? $c->getName() : null);

    expect($names->contains('enabled'))->toBeFalse()
        ->and($names->contains('invite_subject'))->toBeTrue();
});

it('forbids a role without the page permission', function () {
    actAsPortalEmailAdmin(false);

    $this->get('http://admin.hzk.test/portal-email-settings')->assertForbidden();
});

it('sends the invite preview to me', function () {
    Mail::fake();
    actAsPortalEmailAdmin();

    Livewire::test(PortalEmailSettings::class)
        ->callAction('sendInvitePreview')
        ->assertNotified('Preview sent to admin@example.com');

    Mail::assertSent(PortalInviteMail::class, fn (PortalInviteMail $mail): bool => $mail->hasTo('admin@example.com')
        && str_contains($mail->set_password_url, 'sample-token'));
});

it('sends the added preview to me', function () {
    Mail::fake();
    actAsPortalEmailAdmin();

    Livewire::test(PortalEmailSettings::class)
        ->callAction('sendAddedPreview')
        ->assertNotified('Preview sent to admin@example.com');

    Mail::assertSent(PortalAddedMail::class, fn (PortalAddedMail $mail): bool => $mail->hasTo('admin@example.com'));
});
