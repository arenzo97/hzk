<?php

namespace App\Notifications;

use App\Mail\RotaPublishedMail;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "You are on the rota", queued. */
class RotaPublishedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    /** @param  list<string>  $lines */
    public function __construct(public Rota $rota, public array $lines, public ?string $shareUrl = null, public ?string $announcement = null)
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

    public function toMail(User|Person $notifiable): RotaPublishedMail
    {
        return (new RotaPublishedMail($notifiable, $this->rota, $this->lines, $this->shareUrl, $this->announcement))->to($notifiable->routeNotificationFor('mail'));
    }
}
