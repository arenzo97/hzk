<?php

namespace Tests\Feature\Mail\NewUserMailTest;

use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    SiteSetting::current()->update(['site_name' => 'Example Site']);
});

function sam(array $attributes = []): User
{
    return User::factory()->create($attributes + ['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com']);
}

function useTemplate(string $body, string $subject = 'Welcome to {{ site_name }}'): void
{
    MailTemplate::findOrCreateFor(NewUserMail::class)->update(['subject' => $subject, 'html_template' => $body]);
}

function tag(string $id): string
{
    return '<span data-type="mergeTag" data-id="'.$id.'">'.$id.'</span>';
}

it('renders merge tags and values', function () {
    useTemplate('<p>Hi '.tag('first_name').' ('.tag('email').')</p>');

    $mail = (new NewUserMail(sam()))->build();

    expect($mail->render())->toContain('Hi Sam (sam@example.com)')
        ->and($mail->hasSubject('Welcome to Example Site'))->toBeTrue();
});

it('drops an unknown merge tag', function () {
    useTemplate('<p>Hi '.tag('first_name').'['.tag('secret').']</p>');

    $html = (new NewUserMail(sam()))->build()->render();

    expect($html)->toContain('Hi Sam[]')
        ->not->toContain('secret');
});

it('escapes values and does not expand them', function () {
    useTemplate('<p>Hi '.tag('first_name').'</p>');

    $html = (new NewUserMail(sam(['first_name' => '<b>{{ password }}</b>']), 'pw-123'))->build()->render();

    expect($html)->toContain('Hi &lt;b&gt;{{ password }}&lt;/b&gt;')
        ->not->toContain('pw-123');
});

it('includes the password sentence only when there is a password', function () {
    $user = sam();

    $without = (new NewUserMail($user))->build()->render();
    $with = (new NewUserMail($user, 'pw-123'))->build()->render();

    expect($without)->not->toContain('this password')
        ->and($with)->toContain('this password: pw-123')
        ->not->toContain('{{');
});

it('uses the saved password sentence wording and escapes it', function () {
    useTemplate('<p>'.tag('password_sentence').'</p>');
    $template = MailTemplate::findOrCreateFor(NewUserMail::class);
    $template->update(['settings' => [...$template->settings, 'password_sentence' => 'Fallback: {{ password }}']]);

    $html = (new NewUserMail(sam(), '<pw&>'))->build()->render();

    expect($html)->toContain('Fallback: &lt;pw&amp;&gt;');
});

it('does not treat password on its own as a placeholder', function () {
    useTemplate('<p>[{{ password }}]['.tag('password').']</p>');

    $html = (new NewUserMail(sam(), 'pw-123'))->build()->render();

    expect($html)->toContain('[][]')
        ->not->toContain('pw-123');
});

it('creates the default template when it is missing', function () {
    expect(MailTemplate::count())->toBe(0);

    $mail = (new NewUserMail(sam()))->build();

    expect($mail->render())->toContain('Hi Sam,')
        ->and($mail->hasSubject('Welcome to Example Site'))->toBeTrue()
        ->and(MailTemplate::count())->toBe(1);

    $template = MailTemplate::first();
    expect($template->subject)->toBe(NewUserMail::defaultSubject())
        ->and($template->isEnabled())->toBeTrue()
        ->and($template->alsoSendToRoleIds())->toBe([])
        ->and($template->passwordSentence())->toBe(NewUserMail::defaultPasswordSentence());
});

it('has placeholders that match its public properties', function () {
    $variables = NewUserMail::getVariables();
    $placeholders = NewUserMail::PLACEHOLDERS;
    sort($variables);
    sort($placeholders);

    expect($variables)->toBe($placeholders)
        ->and(NewUserMail::PLACEHOLDERS)->toContain('password_sentence')
        ->not->toContain('password');
});

it('fills in the sign-in url and roles', function () {
    $user = sam();
    $user->assignRole(Role::create(['name' => 'editor']), Role::create(['name' => 'author']));

    $mail = new NewUserMail($user);

    expect($mail->sign_in_url)->toBe(Filament::getPanel('admin')->getLoginUrl())
        ->and($mail->roles)->toBe('author, editor')
        ->and($mail->site_name)->toBe('Example Site');
});

it('falls back to the app name for the site name', function () {
    config(['app.name' => 'App Name']);
    SiteSetting::current()->update(['site_name' => null]);

    expect((new NewUserMail(sam()))->site_name)->toBe('App Name');
});

it('has a plain text part', function () {
    useTemplate('<p>Hi '.tag('first_name').'</p><p>Welcome</p>');

    Mail::mailer('array')->to('sam@example.com')->send(new NewUserMail(sam()));
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $text = (string) $message->getTextBody();

    expect((string) $message->getHtmlBody())->toContain('Hi Sam')
        ->and($text)->toContain('Hi Sam')
        ->toContain('Welcome')
        ->not->toContain('<p>');
});
