<?php

namespace App\Notifications;

use App\Mail\RotaChangedMail;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "Your rota dates have changed", queued. */
class RotaChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    /** @param  list<string>  $added
     *  @param  list<string>  $removed */
    public function __construct(public Rota $rota, public array $added, public array $removed, public ?string $shareUrl = null, public ?string $announcement = null)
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

    public function toMail(User|Person $notifiable): RotaChangedMail
    {
        return (new RotaChangedMail($notifiable, $this->rota, $this->added, $this->removed, $this->shareUrl, $this->announcement))->to($notifiable->routeNotificationFor('mail'));
    }
}
