<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Enums\PortalRole;
use App\Filament\Support\SectionMemberFields;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Sections\LastAdminException;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Sections\SectionMembers;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

class SectionMembersPage extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.section-members';

    #[Locked]
    public string $sectionSlug = '';

    public static function getRoutePath(Panel $panel): string
    {
        return '/sections/{slug}/members';
    }

    public function mount(string $slug): void
    {
        $this->sectionSlug = $slug;
        $this->section();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->section()->name.' members';
    }

    /** Re-resolved and re-authorised on every request, so a stale page can never act on a section. */
    /** @return array<string|int, string> Home > Section > Members */
    public function getBreadcrumbs(): array
    {
        return [
            Home::getUrl() => 'Home',
            SectionPage::getUrl(['slug' => $this->sectionSlug]) => $this->section()->name,
            'Members',
        ];
    }

    public function section(): PortalSection
    {
        /** @var User $user */
        $user = auth()->user();
        $section = app(SectionDirectory::class)->findForUser($user, $this->sectionSlug);

        abort_unless(app(SectionDirectory::class)->canManageMembers($user, $section), 404);

        return $section;
    }

    public function backUrl(): string
    {
        return SectionPage::getUrl(['slug' => $this->sectionSlug]);
    }

    public function table(Table $table): Table
    {
        $members = app(SectionMembers::class);

        return $table
            ->relationship(fn () => $this->section()->members())
            ->inverseRelationship('sections')
            ->recordTitleAttribute('name')
            ->columns(SectionMemberFields::columns($members))
            ->headerActions([
                Action::make('invite')
                    ->label('Invite or add')
                    ->icon('heroicon-o-user-plus')
                    ->schema(SectionMemberFields::inviteSchema())
                    ->action(function (array $data) use ($members): void {
                        $this->attempt(fn () => SectionMemberFields::notifyInvite($members->invite(
                            $this->section(),
                            $data['email'],
                            $data['first_name'] ?? null,
                            $data['last_name'] ?? null,
                            PortalRole::from($data['role']),
                            auth()->user(),
                        )));
                    }),
                Action::make('addWithoutAccount')
                    ->label('Add without account')
                    ->icon('heroicon-o-user')
                    ->schema(SectionMemberFields::withoutAccountSchema())
                    ->action(fn (array $data) => $this->attempt(function () use ($members, $data): void {
                        $members->addWithoutAccount($this->section(), $data['first_name'], $data['last_name'], $data['email'] ?? null, $data['phone'] ?? null, auth()->user());
                        Notification::make()->success()->title('Added to the section')->send();
                    })),
            ])
            ->recordActions([ActionGroup::make([
                Action::make('changeRole')
                    ->label('Change role')
                    ->icon('heroicon-o-arrows-right-left')
                    ->schema([SectionMemberFields::roleSelect()])
                    ->fillForm(fn (Person $record): array => ['role' => $record->pivot?->role?->value])
                    ->action(fn (Person $record, array $data) => $this->attempt(function () use ($members, $record, $data): void {
                        $members->changeRole($this->section(), $record, PortalRole::from($data['role']), auth()->user(), $this->asHzkAdmin());
                        Notification::make()->success()->title('Role updated')->send();
                    })),
                Action::make('editTags')
                    ->label('Edit tags')
                    ->icon('heroicon-o-tag')
                    ->schema([SectionMemberFields::tagsInput($this->section())])
                    ->fillForm(fn (Person $record): array => ['tags' => $record->pivot?->tags ?? []])
                    ->action(fn (Person $record, array $data) => $this->attempt(function () use ($members, $record, $data): void {
                        $members->setTags($this->section(), $record, $data['tags'] ?? []);
                        Notification::make()->success()->title('Tags updated')->send();
                    })),
                Action::make('inviteExisting')
                    ->label('Invite')
                    ->icon('heroicon-o-envelope')
                    ->visible(fn (Person $record): bool => $record->user === null)
                    ->schema(SectionMemberFields::inviteExistingSchema())
                    ->fillForm(fn (Person $record): array => ['email' => $record->email])
                    ->action(fn (Person $record, array $data) => $this->attempt(function () use ($members, $record, $data): void {
                        SectionMemberFields::notifyInvite($members->inviteExisting($this->section(), $record, $data['email'], auth()->user()));
                    })),
                Action::make('resendInvite')
                    ->label('Resend invite')
                    ->icon('heroicon-o-envelope')
                    ->visible(fn (Person $record): bool => $members->isPendingMember($record))
                    ->requiresConfirmation()
                    ->action(fn (Person $record) => $this->attempt(function () use ($members, $record): void {
                        $members->resendInvite($this->section(), $record);
                        Notification::make()->success()->title('Invite sent again')->send();
                    })),
                Action::make('remove')
                    ->label('Remove')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (Person $record) => $this->attempt(function () use ($members, $record): void {
                        $members->remove($this->section(), $record, auth()->user(), $this->asHzkAdmin());
                        Notification::make()->success()->title('Removed from the section')->send();
                    })),
            ])->icon('heroicon-m-ellipsis-vertical')->label('Actions')]);
    }

    /** Holders of ManageAllMembers act as Hezekiah admins, who may remove a last admin. */
    private function asHzkAdmin(): bool
    {
        return (bool) auth()->user()?->can('ManageAllMembers:PortalSection');
    }

    private function attempt(callable $change): void
    {
        try {
            $change();
        } catch (LastAdminException|InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }
}
