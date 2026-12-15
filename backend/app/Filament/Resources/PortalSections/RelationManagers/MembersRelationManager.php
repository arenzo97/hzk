<?php

namespace App\Filament\Resources\PortalSections\RelationManagers;

use App\Enums\PortalRole;
use App\Filament\Support\SectionMemberFields;
use App\Models\Person;
use App\Portal\Sections\SectionMembers;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    protected static ?string $title = 'Members';

    public function isReadOnly(): bool
    {
        return false;
    }

    private static function canManage(): bool
    {
        return auth()->user()?->can('Update:PortalSection') ?? false;
    }

    public function table(Table $table): Table
    {
        $members = app(SectionMembers::class);

        return $table
            ->recordTitleAttribute('name')
            ->columns(SectionMemberFields::columns($members))
            ->headerActions([
                Action::make('invite')
                    ->label('Invite or add')
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage())
                    ->schema(SectionMemberFields::inviteSchema())
                    ->action(function (array $data) use ($members): void {
                        try {
                            $result = $members->invite(
                                $this->getOwnerRecord(),
                                $data['email'],
                                $data['first_name'] ?? null,
                                $data['last_name'] ?? null,
                                PortalRole::from($data['role']),
                                auth()->user(),
                            );
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }

                        SectionMemberFields::notifyInvite($result);
                    }),
                Action::make('addWithoutAccount')
                    ->label('Add without account')
                    ->icon('heroicon-o-user')
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage())
                    ->schema(SectionMemberFields::withoutAccountSchema())
                    ->action(function (array $data) use ($members): void {
                        try {
                            $members->addWithoutAccount($this->getOwnerRecord(), $data['first_name'], $data['last_name'], $data['email'] ?? null, $data['phone'] ?? null, auth()->user());
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Added to the section')->send();
                    }),
            ])
            ->recordActions([
                Action::make('changeRole')
                    ->label('Change role')
                    ->icon('heroicon-o-arrows-right-left')
                    ->authorize(fn (): bool => self::canManage())
                    ->schema([SectionMemberFields::roleSelect()])
                    ->fillForm(fn (Person $record): array => ['role' => $record->pivot?->role?->value])
                    ->action(function (Person $record, array $data) use ($members): void {
                        $members->changeRole($this->getOwnerRecord(), $record, PortalRole::from($data['role']), auth()->user(), asHzkAdmin: true);
                        Notification::make()->success()->title('Role updated')->send();
                    }),
                Action::make('editTags')
                    ->label('Edit tags')
                    ->icon('heroicon-o-tag')
                    ->authorize(fn (): bool => self::canManage())
                    ->schema([SectionMemberFields::tagsInput($this->getOwnerRecord())])
                    ->fillForm(fn (Person $record): array => ['tags' => $record->pivot?->tags ?? []])
                    ->action(function (Person $record, array $data) use ($members): void {
                        $members->setTags($this->getOwnerRecord(), $record, $data['tags'] ?? []);
                        Notification::make()->success()->title('Tags updated')->send();
                    }),
                Action::make('inviteExisting')
                    ->label('Invite')
                    ->icon('heroicon-o-envelope')
                    ->authorize(fn (): bool => self::canManage())
                    ->visible(fn (Person $record): bool => self::canManage() && $record->user === null)
                    ->schema(SectionMemberFields::inviteExistingSchema())
                    ->fillForm(fn (Person $record): array => ['email' => $record->email])
                    ->action(function (Person $record, array $data) use ($members): void {
                        try {
                            $result = $members->inviteExisting($this->getOwnerRecord(), $record, $data['email'], auth()->user());
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }

                        SectionMemberFields::notifyInvite($result);
                    }),
                Action::make('resendInvite')
                    ->label('Resend invite')
                    ->icon('heroicon-o-envelope')
                    ->authorize(fn (): bool => self::canManage())
                    ->visible(fn (Person $record): bool => self::canManage() && $members->isPendingMember($record))
                    ->requiresConfirmation()
                    ->action(function (Person $record) use ($members): void {
                        try {
                            $members->resendInvite($this->getOwnerRecord(), $record);
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()->title('Invite sent again')->send();
                    }),
                Action::make('remove')
                    ->label('Remove')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->authorize(fn (): bool => self::canManage())
                    ->requiresConfirmation()
                    ->action(function (Person $record) use ($members): void {
                        $members->remove($this->getOwnerRecord(), $record, auth()->user(), asHzkAdmin: true);
                        Notification::make()->success()->title('Removed from the section')->send();
                    }),
            ]);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        return self::canManage();
    }
}
