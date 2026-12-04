<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            $this->unlinkMicrosoftAction(),
            DeleteAction::make(),
        ];
    }

    private function unlinkMicrosoftAction(): Action
    {
        return Action::make('unlinkMicrosoft')
            ->label('Unlink Microsoft')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canUnlinkMicrosoft())
            ->action(function (): void {
                if (! $this->canUnlinkMicrosoft()) {
                    return;
                }

                $this->userRecord()->socialiteUsers()->where('provider', 'microsoft')->delete();

                Notification::make()
                    ->title('Microsoft account unlinked.')
                    ->success()
                    ->send();
            });
    }

    private function canUnlinkMicrosoft(): bool
    {
        $actor = auth()->user();
        $record = $this->userRecord();

        return $actor instanceof User
            && UserPolicy::isSuperAdmin($actor)
            && $record->hasPassword()
            && $record->socialiteUsers()->where('provider', 'microsoft')->exists();
    }

    private function userRecord(): User
    {
        /** @var User */
        return $this->getRecord();
    }
}
