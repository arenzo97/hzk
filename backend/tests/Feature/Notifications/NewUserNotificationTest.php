<?php

namespace Tests\Feature\Notifications;

use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use App\Notifications\NewUserNotification;
use App\Notifications\NewUserNotifier;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NewUserNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    private function sam(): User
    {
        return User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com']);
    }

    private function alsoSendTo(array $roleIds, bool $enabled = true): void
    {
        MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => $enabled, 'also_send_to_role_ids' => $roleIds]]);
    }

    private function notifier(): NewUserNotifier
    {
        return app(NewUserNotifier::class);
    }

    private function rendered(NewUserNotification $notification, object $notifiable): string
    {
        return $notification->toMail($notifiable)->build()->render();
    }

    public function test_new_user_gets_the_password(): void
    {
        Notification::fake();
        $sam = $this->sam();

        $this->notifier()->send($sam, 'pw-123');

        Notification::assertSentTo($sam, NewUserNotification::class, function (NewUserNotification $notification, array $channels, object $notifiable): bool {
            $mail = $notification->toMail($notifiable);

            return $channels === ['mail']
                && $mail->hasTo('sam@example.com')
                && str_contains($mail->build()->render(), 'pw-123');
        });
    }

    public function test_password_is_hidden_when_mail_only_goes_to_the_log(): void
    {
        $sam = $this->sam();
        $notification = new NewUserNotification($sam, 'pw-123');

        foreach ([
            ['mail.default' => 'log'],
            ['mail.default' => 'integrations', 'mail.fallback_mailer' => 'log'],
        ] as $config) {
            config($config);

            $html = $this->rendered($notification, $sam);

            $this->assertStringNotContainsString('pw-123', $html);
            $this->assertStringContainsString('this password: [hidden]', $html);
        }
    }

    public function test_password_is_kept_when_mail_is_delivered(): void
    {
        config(['mail.default' => 'array']);
        $sam = $this->sam();

        $this->assertStringContainsString('this password: pw-123', $this->rendered(new NewUserNotification($sam, 'pw-123'), $sam));
    }

    public function test_role_members_get_their_own_copy_with_the_new_users_details_and_no_password(): void
    {
        Notification::fake();
        $editor = Role::create(['name' => 'editor']);
        $alice = User::factory()->create(['first_name' => 'Alice', 'email' => 'alice@example.com']);
        $alice->assignRole($editor);
        $this->alsoSendTo([$editor->id]);
        $sam = $this->sam();

        $this->notifier()->send($sam, 'pw-123');

        Notification::assertSentTo($alice, NewUserNotification::class, function (NewUserNotification $notification, array $channels, object $notifiable): bool {
            $mail = $notification->toMail($notifiable);
            $html = $mail->build()->render();

            return $mail->hasTo('alice@example.com')
                && ! $mail->hasTo('sam@example.com')
                && str_contains($html, 'Hi Sam,')
                && ! str_contains($html, 'Alice')
                && ! str_contains($html, 'pw-123');
        });
        Notification::assertSentTimes(NewUserNotification::class, 2);
    }

    public function test_new_user_in_selected_role_gets_one_email(): void
    {
        Notification::fake();
        $editor = Role::create(['name' => 'editor']);
        $sam = $this->sam();
        $sam->assignRole($editor);
        $this->alsoSendTo([$editor->id]);

        $this->notifier()->send($sam, 'pw-123');

        Notification::assertSentToTimes($sam, NewUserNotification::class, 1);
        Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === 'pw-123');
    }

    public function test_member_of_two_selected_roles_gets_one_copy(): void
    {
        Notification::fake();
        $editor = Role::create(['name' => 'editor']);
        $author = Role::create(['name' => 'author']);
        $alice = User::factory()->create();
        $alice->assignRole($editor, $author);
        $this->alsoSendTo([$editor->id, $author->id]);

        $this->notifier()->send($this->sam(), 'pw-123');

        Notification::assertSentToTimes($alice, NewUserNotification::class, 1);
    }

    public function test_disabled_template_sends_nothing(): void
    {
        Notification::fake();
        $this->alsoSendTo([], enabled: false);

        $this->notifier()->send($this->sam(), 'pw-123');

        Notification::assertNothingSent();
    }

    public function test_deleted_role_in_settings_is_ignored(): void
    {
        Notification::fake();
        $editor = Role::create(['name' => 'editor']);
        $this->alsoSendTo([$editor->id]);
        $editor->delete();
        $sam = $this->sam();

        $this->notifier()->send($sam, 'pw-123');

        Notification::assertSentTo($sam, NewUserNotification::class);
        Notification::assertSentTimes(NewUserNotification::class, 1);
    }

    public function test_user_without_email_gets_nothing(): void
    {
        Notification::fake();
        $sam = $this->sam();
        $sam->email = '';

        $this->notifier()->send($sam, 'pw-123');

        Notification::assertNothingSent();
    }

    public function test_is_queued_encrypted_and_after_commit(): void
    {
        $notification = new NewUserNotification($this->sam(), 'pw-123');

        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $notification);
        $this->assertTrue($notification->afterCommit);
        $this->assertSame(3, $notification->tries);
        $this->assertSame([60, 300], $notification->backoff());
        $this->assertSame(['mail'], $notification->via($notification->newUser));
    }

    public function test_queued_payload_does_not_contain_the_password(): void
    {
        config(['queue.default' => 'database']);

        $this->notifier()->send($this->sam(), 'pw-123');

        $payloads = DB::table('jobs')->pluck('payload');
        $this->assertCount(1, $payloads);
        $this->assertStringNotContainsString('pw-123', $payloads[0]);
    }

    public function test_rolled_back_creation_sends_nothing(): void
    {
        config(['queue.default' => 'database']);

        try {
            DB::transaction(function (): void {
                $this->notifier()->send($this->sam(), 'pw-123');

                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, DB::table('jobs')->count());
    }
}
