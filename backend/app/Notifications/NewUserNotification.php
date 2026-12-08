<?php

namespace App\Notifications;

use App\Mail\NewUserMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The "New user added" email, queued. $notifiable is whoever receives it (the new user, or a
 * member of an "also send to" role); every placeholder describes $newUser. The password only
 * goes into the new user's own copy, and the queued payload is encrypted with APP_KEY.
 */
class NewUserNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public User $newUser, public ?string $password)
    {
        $this->afterCommit();
    }

    /** @return array<int, int> seconds to wait before the 2nd and 3rd tries */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): NewUserMail
    {
        $isNewUser = $notifiable instanceof User && $notifiable->is($this->newUser);

        return (new NewUserMail($this->newUser, $isNewUser ? $this->password : null))
            ->to($notifiable->email);
    }
}
