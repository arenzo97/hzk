<?php

namespace Tests\Feature\Notifications\NewUserNotificationTest;

use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use App\Notifications\NewUserNotification;
use App\Notifications\NewUserNotifier;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function sam(): User
{
    return User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith', 'email' => 'sam@example.com']);
}

function alsoSendTo(array $roleIds, bool $enabled = true): void
{
    MailTemplate::findOrCreateFor(NewUserMail::class)->update(['settings' => ['enabled' => $enabled, 'also_send_to_role_ids' => $roleIds]]);
}

function notifier(): NewUserNotifier
{
    return app(NewUserNotifier::class);
}

function rendered(NewUserNotification $notification, object $notifiable): string
{
    return $notification->toMail($notifiable)->build()->render();
}

it('sends the new user their password', function () {
    Notification::fake();
    $sam = sam();

    notifier()->send($sam, 'pw-123');

    Notification::assertSentTo($sam, NewUserNotification::class, function (NewUserNotification $notification, array $channels, object $notifiable): bool {
        $mail = $notification->toMail($notifiable);

        return $channels === ['mail']
            && $mail->hasTo('sam@example.com')
            && str_contains($mail->build()->render(), 'pw-123');
    });
});

it('hides the password when mail only goes to the log', function (array $config) {
    $sam = sam();
    config($config);

    expect(rendered(new NewUserNotification($sam, 'pw-123'), $sam))
        ->not->toContain('pw-123')
        ->toContain('this password: [hidden]');
})->with([
    'log mailer' => [['mail.default' => 'log']],
    'log fallback' => [['mail.default' => 'integrations', 'mail.fallback_mailer' => 'log']],
]);

it('keeps the password when mail is delivered', function () {
    config(['mail.default' => 'array']);
    $sam = sam();

    expect(rendered(new NewUserNotification($sam, 'pw-123'), $sam))->toContain('this password: pw-123');
});

it('sends role members their own copy with the new user\'s details and no password', function () {
    Notification::fake();
    $editor = Role::create(['name' => 'editor']);
    $alice = User::factory()->create(['first_name' => 'Alice', 'email' => 'alice@example.com']);
    $alice->assignRole($editor);
    alsoSendTo([$editor->id]);
    $sam = sam();

    notifier()->send($sam, 'pw-123');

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
});

it('sends one email to a new user who is in a selected role', function () {
    Notification::fake();
    $editor = Role::create(['name' => 'editor']);
    $sam = sam();
    $sam->assignRole($editor);
    alsoSendTo([$editor->id]);

    notifier()->send($sam, 'pw-123');

    Notification::assertSentToTimes($sam, NewUserNotification::class, 1);
    Notification::assertSentTo($sam, NewUserNotification::class, fn (NewUserNotification $notification): bool => $notification->password === 'pw-123');
});

it('sends one copy to a member of two selected roles', function () {
    Notification::fake();
    $editor = Role::create(['name' => 'editor']);
    $author = Role::create(['name' => 'author']);
    $alice = User::factory()->create();
    $alice->assignRole($editor, $author);
    alsoSendTo([$editor->id, $author->id]);

    notifier()->send(sam(), 'pw-123');

    Notification::assertSentToTimes($alice, NewUserNotification::class, 1);
});

it('sends nothing when the template is switched off', function () {
    Notification::fake();
    alsoSendTo([], enabled: false);

    notifier()->send(sam(), 'pw-123');

    Notification::assertNothingSent();
});

it('ignores a deleted role in the settings', function () {
    Notification::fake();
    $editor = Role::create(['name' => 'editor']);
    alsoSendTo([$editor->id]);
    $editor->delete();
    $sam = sam();

    notifier()->send($sam, 'pw-123');

    Notification::assertSentTo($sam, NewUserNotification::class);
    Notification::assertSentTimes(NewUserNotification::class, 1);
});

it('sends nothing to a user without an email', function () {
    Notification::fake();
    $sam = sam();
    $sam->email = '';

    notifier()->send($sam, 'pw-123');

    Notification::assertNothingSent();
});

it('is queued, encrypted and sent after commit', function () {
    $notification = new NewUserNotification(sam(), 'pw-123');

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->afterCommit)->toBeTrue()
        ->and($notification->tries)->toBe(3)
        ->and($notification->backoff())->toBe([60, 300])
        ->and($notification->via($notification->newUser))->toBe(['mail']);
});

it('keeps the password out of the queued payload', function () {
    config(['queue.default' => 'database']);

    notifier()->send(sam(), 'pw-123');

    $payloads = DB::table('jobs')->pluck('payload');
    expect($payloads)->toHaveCount(1)
        ->and($payloads[0])->not->toContain('pw-123');
});

it('sends nothing when the user creation is rolled back', function () {
    config(['queue.default' => 'database']);

    try {
        DB::transaction(function (): void {
            notifier()->send(sam(), 'pw-123');

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);
});
