<?php

namespace App\Notifications;

use App\Mail\RotaAnnouncementMail;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** A rota announcement, by email (when the person has one) and, for account holders, in the portal bell. */
class RotaAnnouncementNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Rota $rota, public string $announcement, public string $url, public bool $mail = true)
    {
        $this->afterCommit();
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return array<int, string> The bell is for account holders only; people without an account get the email alone. */
    public function via(object $notifiable): array
    {
        $mail = $this->mail && trim((string) $notifiable->email) !== '' ? ['mail'] : [];

        return $notifiable instanceof User ? [...$mail, 'database'] : $mail;
    }

    public function toMail(User|Person $notifiable): RotaAnnouncementMail
    {
        return (new RotaAnnouncementMail($notifiable, $this->rota, $this->announcement))->to($notifiable->routeNotificationFor('mail'));
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title('Rota announcement: '.e($this->rota->name))
            ->body(nl2br(e($this->announcement)))
            ->actions([Action::make('view')->label('View rota')->url($this->url)])
            ->getDatabaseMessage();
    }
}
