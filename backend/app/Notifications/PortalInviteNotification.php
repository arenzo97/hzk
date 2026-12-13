<?php

namespace App\Notifications;

use App\Mail\PortalInviteMail;
use App\Models\PortalSection;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The portal invite, queued. It carries the single-use set-password token, so the queued
 * payload is encrypted. Ignores the template's on/off setting: an invite is always sent.
 */
class PortalInviteNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public PortalSection $section, public ?User $invitedBy, public string $token)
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

    public function toMail(User $notifiable): PortalInviteMail
    {
        return (new PortalInviteMail($notifiable, $this->section, $this->invitedBy, $this->token))
            ->to($notifiable->email);
    }
}
