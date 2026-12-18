<?php

namespace App\Notifications;

use App\Mail\RotaAvailabilityRequestMail;
use App\Mail\RotaMailLines;
use App\Models\Rota;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "Give your availability for the rota", queued: the bell, plus the email when the person has one. */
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
        return trim((string) $notifiable->email) !== '' ? ['mail', 'database'] : ['database'];
    }

    public function toMail(User $notifiable): RotaAvailabilityRequestMail
    {
        return (new RotaAvailabilityRequestMail($notifiable, $this->rota))->to($notifiable->email);
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title('Give your availability for '.e($this->rota->name))
            ->actions([Action::make('view')->label('Open the rota')->url(RotaMailLines::rotaUrl($this->rota))])
            ->getDatabaseMessage();
    }
}
