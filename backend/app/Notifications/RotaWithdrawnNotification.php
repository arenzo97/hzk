<?php

namespace App\Notifications;

use App\Mail\RotaWithdrawnMail;
use App\Models\Person;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "The rota has been withdrawn", queued. */
class RotaWithdrawnNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $rotaName)
    {
        $this->afterCommit();
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User|Person $notifiable): RotaWithdrawnMail
    {
        return (new RotaWithdrawnMail($notifiable, $this->rotaName))->to($notifiable->routeNotificationFor('mail'));
    }
}
