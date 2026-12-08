<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\UserSettings;
use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class UserSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    /** @param array<int, string> $permissions */
    private function actAs(array $permissions): User
    {
        $role = Role::create(['name' => 'manager-'.count($permissions)]);

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission));
        }

        $user = User::factory()->create(['email' => 'admin@example.com']);
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function actAsSettingsManager(): User
    {
        return $this->actAs(['ViewAny:User', 'ManageSettings:User']);
    }

    public function test_tabs_show_on_users_and_settings(): void
    {
        $this->actAsSettingsManager();

        $this->get('/users')->assertOk()->assertSee('fi-page-sub-navigation-tabs', false)->assertSeeInOrder(['Users', 'User settings']);
        $this->get('/users/settings')->assertOk()->assertSee('fi-page-sub-navigation-tabs', false)->assertSeeInOrder(['Users', 'User settings', 'New user added']);
    }

    public function test_settings_tab_hidden_without_the_permission(): void
    {
        $this->actAs(['ViewAny:User']);

        $this->get('/users')->assertOk()->assertDontSee('User settings');
    }

    public function test_requires_manage_settings_permission(): void
    {
        $this->actAs(['ViewAny:User']);

        $this->get('/users/settings')->assertForbidden();
    }

    public function test_save_rechecks_the_permission(): void
    {
        $this->actAsSettingsManager();
        $page = Livewire::test(UserSettings::class);

        $this->actingAs(User::factory()->create());

        $page->call('save')->assertForbidden();
    }

    public function test_loads_default_template_and_saves(): void
    {
        $this->actAsSettingsManager();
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
        $this->assertSame('Hello {{ first_name }}', $template->subject);
        $this->assertStringContainsString('Welcome', $template->html_template);
        $this->assertSame([$editor->id], $template->alsoSendToRoleIds());
        $this->assertFalse($template->isEnabled());
        $this->assertSame('Fallback password: {{ password }}', $template->passwordSentence());
    }

    public function test_unknown_subject_placeholder_is_rejected(): void
    {
        $this->actAsSettingsManager();

        Livewire::test(UserSettings::class)
            ->fillForm(['subject' => 'Hi {{ frist_name }}'])
            ->call('save')
            ->assertHasFormErrors(['subject']);

        $this->assertSame(NewUserMail::defaultSubject(), MailTemplate::findOrCreateFor(NewUserMail::class)->subject);
    }

    public function test_password_is_only_allowed_in_the_password_sentence(): void
    {
        $this->actAsSettingsManager();

        Livewire::test(UserSettings::class)
            ->fillForm(['subject' => 'Your password {{ password }}', 'password_sentence' => 'Hi {{ first_name }}, use {{ password }}'])
            ->call('save')
            ->assertHasFormErrors(['subject', 'password_sentence']);

        Livewire::test(UserSettings::class)
            ->fillForm(['password_sentence' => 'Or use this password: {{ password }}'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_subject_longer_than_200_is_rejected(): void
    {
        $this->actAsSettingsManager();

        Livewire::test(UserSettings::class)
            ->fillForm(['subject' => str_repeat('a', 201)])
            ->call('save')
            ->assertHasFormErrors(['subject']);
    }

    public function test_preview_goes_to_me_with_masked_password(): void
    {
        Mail::fake();
        $this->actAsSettingsManager();

        Livewire::test(UserSettings::class)
            ->callAction('sendPreview')
            ->assertNotified('Preview sent to admin@example.com');

        Mail::assertSent(NewUserMail::class, fn (NewUserMail $mail): bool => $mail->hasTo('admin@example.com')
            && str_contains($mail->build()->render(), 'this password: ••••••••'));
    }

    public function test_preview_failure_shows_readable_error(): void
    {
        $this->actAsSettingsManager();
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
    }

    public function test_editor_offers_the_placeholders_as_merge_tags(): void
    {
        $this->actAsSettingsManager();

        $page = Livewire::test(UserSettings::class)->instance();
        $editor = collect($page->form->getFlatComponents())->first(fn ($component): bool => $component instanceof RichEditor);

        $this->assertSame(NewUserMail::PLACEHOLDERS, array_keys($editor->getMergeTags()));
        $this->assertFalse($editor->hasFileAttachments());
    }
}
