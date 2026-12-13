<?php

namespace App\Filament\Resources\PortalSections\RelationManagers;

use App\Enums\PortalRole;
use App\Models\User;
use App\Portal\Sections\InviteResult;
use App\Portal\Sections\SectionMembers;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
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

    private static function roleOptions(): array
    {
        return ['member' => 'Member', 'admin' => 'Portal Admin'];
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
            ->columns([
                TextColumn::make('name')->label('Name'),
                TextColumn::make('email'),
                TextColumn::make('pivot.role')
                    ->label('Role')
                    ->formatStateUsing(fn ($state): string => ($state instanceof PortalRole ? $state : PortalRole::from($state))->value === 'admin' ? 'Portal Admin' : 'Member'),
                TextColumn::make('status')
                    ->state(fn (User $record): string => $members->isPending($record) ? 'Invited' : 'Active')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Invited' ? 'warning' : 'success'),
                TextColumn::make('pivot.created_at')
                    ->label('Joined')
                    ->dateTime(),
            ])
            ->headerActions([
                Action::make('invite')
                    ->label('Invite or add')
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn (): bool => self::canManage())
                    ->authorize(fn (): bool => self::canManage())
                    ->schema([
                        TextInput::make('email')->email()->required(),
                        TextInput::make('first_name')->helperText('Needed only for someone new.'),
                        TextInput::make('last_name'),
                        Select::make('role')->options(self::roleOptions())->default('member')->required(),
                    ])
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

                        match ($result) {
                            InviteResult::Invited => Notification::make()->success()->title('Invite sent')->send(),
                            InviteResult::Added => Notification::make()->success()->title('Added to the section; they have been emailed')->send(),
                            InviteResult::AlreadyMember => Notification::make()->warning()->title('Already a member of this section')->send(),
                        };
                    }),
            ])
            ->recordActions([
                Action::make('changeRole')
                    ->label('Change role')
                    ->icon('heroicon-o-arrows-right-left')
                    ->authorize(fn (): bool => self::canManage())
                    ->schema([
                        Select::make('role')->options(self::roleOptions())->required(),
                    ])
                    ->fillForm(fn (User $record): array => ['role' => $record->portalRoleIn($this->getOwnerRecord())?->value])
                    ->action(function (User $record, array $data) use ($members): void {
                        $members->changeRole($this->getOwnerRecord(), $record, PortalRole::from($data['role']), auth()->user(), asHzkAdmin: true);
                        Notification::make()->success()->title('Role updated')->send();
                    }),
                Action::make('resendInvite')
                    ->label('Resend invite')
                    ->icon('heroicon-o-envelope')
                    ->authorize(fn (): bool => self::canManage())
                    ->visible(fn (User $record): bool => self::canManage() && $members->isPending($record))
                    ->requiresConfirmation()
                    ->action(function (User $record) use ($members): void {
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
                    ->action(function (User $record) use ($members): void {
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
