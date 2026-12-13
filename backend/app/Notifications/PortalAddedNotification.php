<?php

namespace App\Notifications;

use App\Mail\PortalAddedMail;
use App\Models\PortalSection;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "Added to a portal section", queued. Ignores the template's on/off setting: always sent. */
class PortalAddedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public PortalSection $section)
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

    public function toMail(User $notifiable): PortalAddedMail
    {
        return (new PortalAddedMail($notifiable, $this->section))->to($notifiable->email);
    }
}
