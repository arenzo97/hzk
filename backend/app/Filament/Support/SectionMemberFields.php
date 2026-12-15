<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\PortalRole;
use App\Models\Person;
use App\Models\PortalSection;
use App\Portal\Sections\InviteResult;
use App\Portal\Sections\SectionMembers;
use App\Portal\Tags;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;

/**
 * The columns and form fields for a section's members, shared by the admin relation
 * manager and the portal Members page. Portal roles only: Shield roles are never offered.
 */
class SectionMemberFields
{
    /** @return array<string, string> */
    public static function roleOptions(): array
    {
        return [PortalRole::Member->value => 'Member', PortalRole::Admin->value => 'Portal Admin'];
    }

    public static function roleSelect(): Select
    {
        return Select::make('role')->options(self::roleOptions())->required();
    }

    public static function tagsInput(PortalSection $section): TagsInput
    {
        return TagsInput::make('tags')->suggestions(fn (): array => Tags::suggestionsFor($section))->nestedRecursiveRules(['max:30'])->rule('max:20')->helperText('For example: keys, vocals, sound. Shown in lowercase.');
    }

    /** @return array<int, mixed> */
    public static function inviteSchema(): array
    {
        return [
            TextInput::make('email')->email()->required(),
            TextInput::make('first_name')->helperText('Needed only for someone new.'),
            TextInput::make('last_name'),
            self::roleSelect()->default(PortalRole::Member->value),
        ];
    }

    /** @return array<int, mixed> */
    public static function withoutAccountSchema(): array
    {
        return [
            TextInput::make('first_name')->required(),
            TextInput::make('last_name')->required(),
            TextInput::make('email')->email()->helperText('Optional. Lets you invite them later.'),
            TextInput::make('phone')->tel(),
        ];
    }

    /** @return array<int, mixed> */
    public static function inviteExistingSchema(): array
    {
        return [TextInput::make('email')->email()->required()];
    }

    /** @return array<int, TextColumn> */
    public static function columns(SectionMembers $members): array
    {
        return [
            TextColumn::make('name')->label('Name'),
            TextColumn::make('email')->visibleFrom('md'),
            TextColumn::make('pivot.role')
                ->label('Role')
                ->formatStateUsing(fn ($state): string => self::roleOptions()[$state instanceof PortalRole ? $state->value : $state] ?? (string) $state),
            TextColumn::make('status')
                ->state(fn (Person $record): string => $record->user === null ? 'No account' : ($members->isPendingMember($record) ? 'Invited' : 'Active'))
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'No account' => 'gray',
                    'Invited' => 'warning',
                    default => 'success',
                }),
            TextColumn::make('pivot.tags')
                ->label('Tags')
                ->badge()
                ->state(fn (Person $record): array => $record->pivot?->tags ?? [])
                ->visibleFrom('md'),
            TextColumn::make('pivot.created_at')
                ->label('Joined')
                ->dateTime()
                ->visibleFrom('lg'),
        ];
    }

    public static function notifyInvite(InviteResult $result): void
    {
        match ($result) {
            InviteResult::Invited => Notification::make()->success()->title('Invite sent')->send(),
            InviteResult::Added => Notification::make()->success()->title('Added to the section; they have been emailed')->send(),
            InviteResult::AlreadyMember => Notification::make()->warning()->title('Already a member of this section')->send(),
        };
    }
}
