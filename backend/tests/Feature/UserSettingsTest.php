<?php

namespace Tests\Feature\UserSettingsTest;

use App\Filament\Resources\Users\Pages\UserSettings;
use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

/** @param array<int, string> $permissions */
function actAs(array $permissions): User
{
    $role = Role::create(['name' => 'manager-'.count($permissions)]);

    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission));
    }

    $user = User::factory()->create(['email' => 'admin@example.com']);
    $user->assignRole($role);
    test()->actingAs($user);

    return $user;
}

function actAsSettingsManager(): User
{
    return actAs(['ViewAny:User', 'ManageSettings:User']);
}

it('shows the tabs on users and settings', function () {
    actAsSettingsManager();

    $this->get('/users')->assertOk()->assertSee('fi-page-sub-navigation-tabs', false)->assertSeeInOrder(['Users', 'User settings']);
    $this->get('/users/settings')->assertOk()->assertSee('fi-page-sub-navigation-tabs', false)->assertSeeInOrder(['Users', 'User settings', 'New user added']);
});

it('hides the settings tab without the permission', function () {
    actAs(['ViewAny:User']);

    $this->get('/users')->assertOk()->assertDontSee('User settings');
});

it('requires the manage settings permission', function () {
    actAs(['ViewAny:User']);

    $this->get('/users/settings')->assertForbidden();
});

it('rechecks the permission on save', function () {
    actAsSettingsManager();
    $page = Livewire::test(UserSettings::class);

    $this->actingAs(User::factory()->create());

    $page->call('save')->assertForbidden();
});

it('loads the default template and saves changes', function () {
    actAsSettingsManager();
    $editor = Role::create(['name' => 'editor']);

    Livewire::test(UserSettings::class)
        ->assertSchemaStateSet([
            'enabled' => true,
            'subject' => NewUserMail::defaultSubject(),
            'password_sentence' => NewUserMail::defaultPasswordSentence(),
        ])
        ->fillForm([
            'enabled' => false,
            'subject' => 'Hello {{ first_name }}',
            'html_template' => '<p>Welcome</p>',
            'password_sentence' => 'Fallback password: {{ password }}',
            'also_send_to_role_ids' => [$editor->id],
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved');

    $template = MailTemplate::findOrCreateFor(NewUserMail::class);
    expect($template->subject)->toBe('Hello {{ first_name }}')
        ->and($template->html_template)->toContain('Welcome')
        ->and($template->alsoSendToRoleIds())->toBe([$editor->id])
        ->and($template->isEnabled())->toBeFalse()
        ->and($template->passwordSentence())->toBe('Fallback password: {{ password }}');
});

it('rejects an unknown subject placeholder', function () {
    actAsSettingsManager();

    Livewire::test(UserSettings::class)
        ->fillForm(['subject' => 'Hi {{ frist_name }}'])
        ->call('save')
        ->assertHasFormErrors(['subject']);

    expect(MailTemplate::findOrCreateFor(NewUserMail::class)->subject)->toBe(NewUserMail::defaultSubject());
});

it('only allows the password in the password sentence', function () {
    actAsSettingsManager();

    Livewire::test(UserSettings::class)
        ->fillForm(['subject' => 'Your password {{ password }}', 'password_sentence' => 'Hi {{ first_name }}, use {{ password }}'])
        ->call('save')
        ->assertHasFormErrors(['subject', 'password_sentence']);

    Livewire::test(UserSettings::class)
        ->fillForm(['password_sentence' => 'Or use this password: {{ password }}'])
        ->call('save')
        ->assertHasNoFormErrors();
});

it('rejects a subject longer than 200 characters', function () {
    actAsSettingsManager();

    Livewire::test(UserSettings::class)
        ->fillForm(['subject' => str_repeat('a', 201)])
        ->call('save')
        ->assertHasFormErrors(['subject']);
});

it('sends the preview to me with the password masked', function () {
    Mail::fake();
    actAsSettingsManager();

    Livewire::test(UserSettings::class)
        ->callAction('sendPreview')
        ->assertNotified('Preview sent to admin@example.com');

    Mail::assertSent(NewUserMail::class, fn (NewUserMail $mail): bool => $mail->hasTo('admin@example.com')
        && str_contains($mail->build()->render(), 'this password: ••••••••'));
});

it('shows a readable error when the preview fails', function () {
    actAsSettingsManager();
    Mail::shouldReceive('to')->andThrow(new TransportException('Unable to send an email: {"error":{"code":"ErrorAccessDenied","message":"No Mail.Send permission."}} (code 403).'));

    Livewire::test(UserSettings::class)
        ->callAction('sendPreview')
        ->assertNotified(
            Notification::make()
                ->danger()
                ->title('Preview failed')
                ->body('ErrorAccessDenied: No Mail.Send permission.')
                ->persistent(),
        );
});

it('offers the placeholders as merge tags in the editor', function () {
    actAsSettingsManager();

    $page = Livewire::test(UserSettings::class)->instance();
    $editor = collect($page->form->getFlatComponents())->first(fn ($component): bool => $component instanceof RichEditor);

    expect(array_keys($editor->getMergeTags()))->toBe(NewUserMail::PLACEHOLDERS)
        ->and($editor->hasFileAttachments())->toBeFalse();
});
