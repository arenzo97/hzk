<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Notifications\NewUserNotifier;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * The password as typed, for the welcome email only. Private, so Livewire never sends it to
     * the browser or keeps it between requests; the model only ever gets the hash.
     */
    private ?string $plainPassword = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->plainPassword = filled($data['password'] ?? null) ? (string) $data['password'] : null;

        return $data;
    }

    protected function afterCreate(): void
    {
        app(NewUserNotifier::class)->send($this->record, $this->plainPassword);

        $this->plainPassword = null;
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('User created')
            ->body('A welcome email is on its way to '.$this->record->email.'.');
    }
}
