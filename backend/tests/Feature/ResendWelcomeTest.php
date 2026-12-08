<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use App\Notifications\NewUserNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ResendWelcomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        Notification::fake();
    }

    /** @param array<int, string> $actions */
    private function actAs(array $actions = ['ViewAny', 'View', 'Update']): User
    {
        $role = Role::create(['name' => 'manager']);

        foreach ($actions as $action) {
            $role->givePermissionTo(Permission::findOrCreate("{$action}:User"));
        }

        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        return $admin;
    }

    private function sam(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com', 'password' => 'Old-Pass-1']);
    }

    private function page(User $user): Testable
    {
        return Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()]);
    }

    public function test_logging_in_records_last_login(): void
    {
        $sam = $this->sam();
        $this->assertNull($sam->last_login_at);

        Auth::login($sam);

        $this->assertNotNull($sam->fresh()->last_login_at);
    }

    public function test_button_shows_only_until_the_user_has_logged_in(): void
    {
        $this->actAs();
        $sam = $this->sam();

        $this->page($sam)->assertActionVisible('sendWelcome');

        $sam->forceFill(['last_login_at' => now()])->save();

        $this->page($sam)->assertActionHidden('sendWelcome');
    }

    public function test_button_needs_update_permission(): void
    {
        $this->actAs(['ViewAny', 'View']);

        $this->page($this->sam())->assertActionHidden('sendWelcome');
    }

    public function test_resend_without_password_keeps_the_password_and_sends_no_copies(): void
    {
        $this->actAs();
        $editor = Role::create(['name' => 'editor']);
        User::factory()->create()->assignRole($editor);
        MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => true, 'also_send_to_role_ids' => [$editor->id]]]);
        $sam = $this->sam();

        $this->page($sam)
            ->callAction('sendWelcome', data: ['set_password' => false])
            ->assertHasNoActionErrors()
            ->assertNotified('Welcome email on its way to sam@example.com');

        Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === null);
        Notification::assertSentTimes(NewUserNotification::class, 1);
        $this->assertTrue(Hash::check('Old-Pass-1', $sam->fresh()->password));
    }

    public function test_resend_with_a_new_password_sets_and_includes_it(): void
    {
        $this->actAs();
        $sam = $this->sam();

        $this->page($sam)
            ->callAction('sendWelcome', data: ['set_password' => true, 'password' => 'New-Pass-123'])
            ->assertHasNoActionErrors();

        Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === 'New-Pass-123');
        $this->assertTrue(Hash::check('New-Pass-123', $sam->fresh()->password));
    }

    public function test_new_password_is_prefilled_and_validated(): void
    {
        $this->actAs();
        $sam = $this->sam();

        $this->page($sam)
            ->mountAction('sendWelcome')
            ->assertSchemaStateSet(['set_password' => false])
            ->tap(fn ($page) => $this->assertGreaterThanOrEqual(12, strlen((string) $page->instance()->mountedActions[0]['data']['password'])))
            ->setActionData(['set_password' => true, 'password' => 'short'])
            ->callMountedAction()
            ->assertHasActionErrors(['password']);

        Notification::assertNothingSent();
        $this->assertTrue(Hash::check('Old-Pass-1', $sam->fresh()->password));
    }

    public function test_disabled_template_warns_and_sends_nothing(): void
    {
        $this->actAs();
        MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => false]]);
        $sam = $this->sam();

        $this->page($sam)
            ->callAction('sendWelcome', data: ['set_password' => true, 'password' => 'New-Pass-123'])
            ->assertNotified('The welcome email is switched off');

        Notification::assertNothingSent();
        $this->assertTrue(Hash::check('Old-Pass-1', $sam->fresh()->password));
    }

    public function test_action_rechecks_permission(): void
    {
        $this->actAs();
        $sam = $this->sam();
        $page = $this->page($sam)->mountAction('sendWelcome');

        $this->actingAs(User::factory()->create());

        $page->callMountedAction()->assertForbidden();
        Notification::assertNothingSent();
    }
}
