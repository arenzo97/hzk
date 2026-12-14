<?php

namespace App\Notifications;

use App\Mail\RotaAvailabilityRequestMail;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "Give your availability for the rota", queued. */
class RotaAvailabilityRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Rota $rota)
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

    public function toMail(User|Person $notifiable): RotaAvailabilityRequestMail
    {
        return (new RotaAvailabilityRequestMail($notifiable, $this->rota))->to($notifiable->routeNotificationFor('mail'));
    }
}
