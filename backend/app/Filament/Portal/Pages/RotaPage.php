<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Enums\AvailabilityMode;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\PortalHosts;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaChanges;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Rotas\RotaProgress;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Shares\PublicShares;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class RotaPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.rota';

    private const SILENT = 'Nobody will be emailed or notified. Members and the public will see the new version.';

    #[Locked]
    public string $sectionSlug = '';

    #[Locked]
    public int $rotaId = 0;

    #[Url(as: 'tab')]
    public string $tab = '';

    public string $announcementDraft = '';

    /** Per-request memo of publishState(); cleared whenever an action changes it. */
    private ?string $publishState = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/sections/{slug}/rotas/{rota}';
    }

    public static function urlFor(PortalSection $section, Rota $rota): string
    {
        return static::getUrl(['slug' => $section->slug, 'rota' => $rota->getKey()], panel: 'portal');
    }

    public function mount(string $slug, string $rota): void
    {
        abort_unless(ctype_digit($rota), 404);

        $this->sectionSlug = $slug;
        $this->rotaId = (int) $rota;
        $this->rota();
        $this->announcementDraft = $this->canManageRotas() ? (string) $this->rota()->announcement : '';

        if (! array_key_exists($this->tab, $this->tabs())) {
            $this->tab = $this->defaultTab();
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->rota()->name;
    }

    /** @return array<string|int, string> Home > Section > Rotas > Rota, then > Step for managers */
    public function getBreadcrumbs(): array
    {
        $crumbs = [
            Home::getUrl() => 'Home',
            SectionPage::getUrl(['slug' => $this->sectionSlug]) => $this->section()->name,
            SectionRotasPage::getUrl(['slug' => $this->sectionSlug]) => 'Rotas',
        ];

        if (! $this->canManageRotas()) {
            $crumbs[] = $this->rota()->name;

            return $crumbs;
        }

        $crumbs[static::urlFor($this->section(), $this->rota())] = $this->rota()->name;
        $crumbs[] = $this->steps()[$this->tab] ?? 'Published rota';

        return $crumbs;
    }

    /** Re-resolved on every request; a non-visible section or rota is a 404. */
    public function section(): PortalSection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->findForUser($user, $this->sectionSlug);
    }

    public function rota(): Rota
    {
        /** @var User $user */
        $user = auth()->user();
        $section = $this->section();

        $rota = $section->rotas()->whereKey($this->rotaId)->first();
        abort_if($rota === null || ! app(RotaDirectory::class)->visibleTo($user, $section)->contains('id', $rota->getKey()), 404);

        return $rota;
    }

    public function canManageRotas(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->canManageRotas($user, $this->section());
    }

    /** Managers and ViewAll holders get the step-by-step wizard; ViewAll alone sees it read-only. */
    public function isWizard(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return $this->canManageRotas() || app(SectionDirectory::class)->canViewAll($user);
    }

    /** @return array<string, string> The wizard steps in order (keys are the ?tab= values); empty for members. */
    public function steps(): array
    {
        return $this->isWizard()
            ? ['calendar' => 'Dates', 'availability' => 'Availability', 'build' => 'Build', 'publish' => 'Review & publish']
            : [];
    }

    /** @return array<string, array{status: string, done: bool}> */
    public function stepProgress(): array
    {
        return $this->isWizard() ? app(RotaProgress::class)->for($this->rota()) : [];
    }

    /** @return array<string, string> Every key the page accepts: wizard steps plus the published view, or the members' tabs. */
    public function tabs(): array
    {
        $rota = $this->rota()->isPublished() ? ['rota' => 'Rota'] : [];

        if ($this->isWizard()) {
            return $this->steps() + $rota;
        }

        return $this->memberTabs();
    }

    /** @return array<string, string> */
    private function memberTabs(): array
    {
        $rota = $this->rota()->isPublished() ? ['rota' => 'Rota'] : [];

        return $this->rota()->availability_open ? ['availability' => 'Availability'] + $rota : $rota + ['availability' => 'Availability'];
    }

    /** Managers start at the first step; everyone else where members land (availability while open, else the published rota). */
    private function defaultTab(): string
    {
        return $this->canManageRotas() ? 'calendar' : (string) array_key_first($this->memberTabs());
    }

    public function updatedTab(): void
    {
        $this->publishState = null;
        if (! array_key_exists($this->tab, $this->tabs())) {
            $this->tab = $this->defaultTab();
        }
    }

    public function nextStep(): void
    {
        $this->moveStep(1);
    }

    public function previousStep(): void
    {
        $this->moveStep(-1);
    }

    /** Navigation only: no step is gated, and members (no steps) stay put. */
    private function moveStep(int $by): void
    {
        $keys = array_keys($this->steps());
        $at = array_search($this->tab, $keys, true);

        if ($at !== false && isset($keys[$at + $by])) {
            $this->selectTab($keys[$at + $by]);
        }
    }

    public function selectTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->publishState = null;
            $this->tab = $tab;

            // The step content is replaced above the clicked button: focus the current step so the change is heard.
            if (array_key_exists($tab, $this->steps())) {
                $this->dispatch('portal-focus', id: 'rota-current-step');
            }
        }
    }

    /** Saves and sends the announcement now, after a confirm naming how many are told; managers only. */
    public function sendAnnouncementAction(): Action
    {
        return $this->managerAction('sendAnnouncement')
            ->label('Send announcement')
            ->icon('heroicon-o-paper-airplane')
            ->size('sm')
            ->disabled(fn (): bool => trim($this->announcementDraft) === '' || $this->announcementRecipientCount() === 0)
            ->requiresConfirmation()
            ->modalHeading(fn (): string => 'Send to '.$this->announcementRecipientCount().' '.str('person')->plural($this->announcementRecipientCount()).'?')
            ->modalDescription('Everyone with an account on an upcoming date gets it in the bell, and by email if they have one. People without an account are not notified.')
            ->modalSubmitActionLabel('Send')
            ->action(function (): void {
                $rota = $this->guard();
                $this->validate(['announcementDraft' => ['required', 'string', 'max:1000']]);

                $sent = app(RotaPublisher::class)->sendAnnouncement($rota, $this->announcementDraft);
                $this->announcementDraft = (string) $this->rota()->announcement;

                $sent > 0
                    ? Notification::make()->title('Announcement sent to '.$sent.' '.str('person')->plural($sent))->success()->send()
                    : Notification::make()->title('Nobody to send the announcement to')->warning()->send();
            });
    }

    /**
     * The Availability step's one share button: a modal with "Share to users" (email + bell to account holders) and
     * "Share public link" (the trust-based /r/ link for people without an account). Managers only, on every action.
     */
    public function shareAvailabilityAction(): Action
    {
        return Action::make('shareAvailability')
            ->label('Share availability link')
            ->icon('heroicon-o-share')
            ->color('gray')
            ->visible(fn (): bool => $this->canManageRotas() && $this->tab === 'availability')
            ->authorize(fn (): bool => $this->canManageRotas())
            ->modalHeading('Share availability')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->fillForm(['onlyUnanswered' => true])
            ->schema(fn (): array => [
                Tabs::make('Share availability')->tabs([
                    Tab::make('Share to users')->schema($this->shareToUsersSchema()),
                    Tab::make('Share public link')->schema([
                        View::make('filament.portal.partials.public-rota-link')
                            ->viewData(fn (): array => ['publicUrl' => $this->publicRotaUrl()]),
                        Actions::make([$this->turnOnPublicLinkAction(), $this->turnOffPublicLinkAction()])->key('publicLinkActions'),
                        Text::make('Anyone with the link can answer for anyone on the list, so only share it with your team.')
                            ->extraAttributes(['class' => 'portal-announcement-hint']),
                    ]),
                ]),
            ]);
    }

    /** @return array<int, Component> */
    private function shareToUsersSchema(): array
    {
        $rota = $this->rota();

        if (! $rota->availability_open) {
            return [
                Text::make('This rota is not collecting availability, so there is nothing to send. Turn on Collect availability in the Dates step first.'),
            ];
        }

        return [
            Text::make('Emails section members who have an account, and notifies them in the portal bell, asking them to give their availability. People without an account are never notified: share the public link with them instead.'),
            Text::make(fn (): string => 'An availability request was sent automatically to everyone with an account when collection opened ('.$this->rota()->availability_requested_at?->timezone(PortalTime::timezone())->format('j M Y').').')
                ->visible(fn (): bool => $this->rota()->availability_requested_at !== null),
            Toggle::make('onlyUnanswered')
                ->label('Only people who haven\'t answered yet')
                ->default(true)
                ->live(),
            Text::make(fn (Get $get): string => $this->recipientMessage((bool) $get('onlyUnanswered')))
                ->extraAttributes(['role' => 'status']),
            Actions::make([
                Action::make('sendAvailabilityRequest')
                    ->label('Send request')
                    ->icon('heroicon-o-paper-airplane')
                    ->authorize(fn (): bool => $this->canManageRotas())
                    ->disabled(fn (Get $get): bool => $this->availabilityRecipientCount((bool) $get('onlyUnanswered')) === 0)
                    ->action(function (Get $get): void {
                        $rota = $this->guard();

                        if (! $rota->availability_open) {
                            Notification::make()->title('This rota is not collecting availability')->danger()->send();

                            return;
                        }

                        $sent = app(RotaPublisher::class)->requestAvailability($rota, onlyUnanswered: (bool) $get('onlyUnanswered'), again: true);

                        $sent > 0
                            ? Notification::make()->title('Availability request sent to '.$sent.' '.str('person')->plural($sent))->success()->send()
                            : Notification::make()->title('Nobody to send the request to')->warning()->send();
                    }),
            ])->key('sendRequestActions'),
        ];
    }

    public function availabilityRecipientCount(bool $onlyUnanswered): int
    {
        return $this->canManageRotas() ? app(RotaPublisher::class)->availabilityRequestRecipients($this->rota(), $onlyUnanswered)->count() : 0;
    }

    private function recipientMessage(bool $onlyUnanswered): string
    {
        $count = $this->availabilityRecipientCount($onlyUnanswered);

        return match (true) {
            $count > 0 => 'Send to '.$count.' '.str('person')->plural($count).'.',
            $onlyUnanswered => 'Everyone with an account has answered. Turn off the switch above to ask everyone again.',
            default => 'Nobody in this section has an account to send to.',
        };
    }

    /** Turns the trust-based public rota link on; managers only. Lives in the share modal. */
    private function turnOnPublicLinkAction(): Action
    {
        return Action::make('turnOnPublicLink')
            ->label('Turn on public link')
            ->icon('heroicon-o-globe-alt')
            ->visible(fn (): bool => $this->canManageRotas() && $this->publicRotaUrl() === null)
            ->authorize(fn (): bool => $this->canManageRotas())
            ->action(function (): void {
                app(PublicShares::class)->create($this->guard(), auth()->user(), PublicShares::PUBLIC_ROTA);
                Notification::make()->title('Public link turned on')->success()->send();
            });
    }

    /** Revokes the public rota link; managers only. Lives in the share modal. */
    private function turnOffPublicLinkAction(): Action
    {
        return Action::make('turnOffPublicLink')
            ->label('Turn off')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->outlined()
            ->size('sm')
            ->visible(fn (): bool => $this->canManageRotas() && $this->publicRotaUrl() !== null)
            ->authorize(fn (): bool => $this->canManageRotas())
            ->requiresConfirmation()
            ->modalDescription('The public link stops working. Turning it on again creates a new link.')
            ->action(function (): void {
                $share = app(PublicShares::class)->activeFor($this->guard(), PublicShares::PUBLIC_ROTA);
                if ($share) {
                    app(PublicShares::class)->revoke($share);
                }
                Notification::make()->title('Public link turned off')->success()->send();
            });
    }

    public function announcementRecipientCount(): int
    {
        return $this->canManageRotas() ? app(RotaPublisher::class)->announcementRecipients($this->rota())->count() : 0;
    }

    public function shareUrl(): ?string
    {
        $share = app(PublicShares::class)->activeFor($this->rota());

        return $share ? rtrim(PortalHosts::homeUrl(), '/').'/share/'.$share->token : null;
    }

    /** The trust-based public rota link (/r/{token}), managers only; null when it's off. */
    public function publicRotaUrl(): ?string
    {
        if (! $this->canManageRotas()) {
            return null;
        }

        $share = app(PublicShares::class)->activeFor($this->rota(), PublicShares::PUBLIC_ROTA);

        return $share ? rtrim(PortalHosts::homeUrl(), '/').'/r/'.$share->token : null;
    }

    public function pendingChanges(): RotaChanges
    {
        return app(RotaPublisher::class)->pendingChanges($this->rota());
    }

    /** draft | pending (published, with unpublished changes) | clean (published, up to date); null off the publish tab. */
    public function publishState(): ?string
    {
        if (! $this->onPublishTab()) {
            return null;
        }

        return $this->publishState ??= match (true) {
            ! $this->rota()->isPublished() => 'draft',
            $this->pendingChanges()->isEmpty() => 'clean',
            default => 'pending',
        };
    }

    private function runPublish(bool $notify): void
    {
        app(RotaPublisher::class)->publish($this->guard(), $notify);
        $this->publishState = null;
        Notification::make()->title($notify ? 'Rota published and people notified' : 'Rota published')->success()->send();
    }

    private function runPublishChanges(bool $notify): void
    {
        app(RotaPublisher::class)->publishChanges($this->guard(), $notify);
        $this->publishState = null;
        Notification::make()->title($notify ? 'Changes published and people notified' : 'Changes published')->success()->send();
    }

    private function unpublishAction(string $name, bool $notify): Action
    {
        return $this->managerAction($name)
            ->label($notify ? 'Unpublish and notify' : 'Unpublish')
            ->icon($notify ? 'heroicon-o-bell-alert' : 'heroicon-o-arrow-uturn-left')
            ->requiresConfirmation()
            ->modalDescription('The rota is withdrawn and its share link stops working. '.($notify ? 'Everyone assigned to a future date will be emailed.' : 'Nobody will be emailed or notified.'))
            ->action(function () use ($notify): void {
                app(RotaPublisher::class)->unpublish($this->guard(), $notify);
                $this->publishState = null;
                Notification::make()->title($notify ? 'Rota unpublished and people notified' : 'Rota unpublished')->success()->send();
            });
    }

    private function onPublishTab(): bool
    {
        return $this->tab === 'publish' && $this->canManageRotas();
    }

    /** Every action re-checks the manager rule on the server, whatever the client sends. */
    private function managerAction(string $name): Action
    {
        return Action::make($name)
            ->visible(fn (): bool => $this->onPublishTab())
            ->authorize(fn (): bool => $this->canManageRotas());
    }

    private function guard(): Rota
    {
        abort_unless($this->canManageRotas(), 404);

        return $this->rota();
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                $this->managerAction('publish')
                    ->label('Publish')
                    ->icon('heroicon-o-megaphone')
                    ->visible(fn (): bool => $this->publishState() === 'draft')
                    ->requiresConfirmation()
                    ->modalDescription(self::SILENT)
                    ->action(fn () => $this->runPublish(notify: false)),
                $this->managerAction('publishChanges')
                    ->label('Publish changes')
                    ->icon('heroicon-o-megaphone')
                    ->visible(fn (): bool => $this->publishState() === 'pending')
                    ->requiresConfirmation()
                    ->modalDescription(self::SILENT)
                    ->action(fn () => $this->runPublishChanges(notify: false)),
                $this->unpublishAction('unpublish', notify: false)
                    ->color('gray')
                    ->visible(fn (): bool => $this->publishState() === 'clean'),
                ActionGroup::make([
                    $this->managerAction('publishAndNotify')
                        ->label('Publish and notify')
                        ->icon('heroicon-o-bell-alert')
                        ->visible(fn (): bool => $this->publishState() === 'draft')
                        ->requiresConfirmation()
                        ->modalDescription('Everyone assigned to a future date will be emailed.')
                        ->action(fn () => $this->runPublish(notify: true)),
                    $this->managerAction('publishChangesAndNotify')
                        ->label('Publish changes and notify')
                        ->icon('heroicon-o-bell-alert')
                        ->visible(fn (): bool => $this->publishState() === 'pending')
                        ->requiresConfirmation()
                        ->modalDescription('Members and the public will see the new version. People added or removed will be emailed.')
                        ->action(fn () => $this->runPublishChanges(notify: true)),
                    $this->unpublishAction('unpublishFromMenu', notify: false)
                        ->visible(fn (): bool => $this->publishState() === 'pending'),
                    $this->unpublishAction('unpublishAndNotify', notify: true)
                        ->visible(fn (): bool => in_array($this->publishState(), ['pending', 'clean'], true)),
                ])->icon('heroicon-m-chevron-down')->label('More publish options')->hiddenLabel()->button()
                    ->color(fn (): string => $this->publishState() === 'clean' ? 'gray' : 'primary'),
            ])->buttonGroup()->visible(fn (): bool => $this->publishState() !== null),
            $this->managerAction('createShare')
                ->label('Create share link')
                ->visible(fn (): bool => $this->onPublishTab() && $this->rota()->isPublished() && $this->shareUrl() === null)
                ->action(fn () => app(PublicShares::class)->create($this->guard(), auth()->user())),
            $this->managerAction('regenerateShare')
                ->label('Regenerate link')
                ->visible(fn (): bool => $this->onPublishTab() && $this->shareUrl() !== null)
                ->requiresConfirmation()
                ->modalDescription('The old link stops working.')
                ->action(fn () => app(PublicShares::class)->regenerate($this->guard(), auth()->user())),
            $this->managerAction('revokeShare')
                ->label('Revoke link')
                ->color('danger')
                ->visible(fn (): bool => $this->onPublishTab() && $this->shareUrl() !== null)
                ->requiresConfirmation()
                ->action(function (): void {
                    $share = app(PublicShares::class)->activeFor($this->guard());
                    if ($share) {
                        app(PublicShares::class)->revoke($share);
                    }
                }),
            ActionGroup::make([
                Action::make('settings')
                    ->label('Settings')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->visible(fn (): bool => $this->canManageRotas())
                    ->authorize(fn (): bool => $this->canManageRotas())
                    ->fillForm(fn (): array => ['name' => $this->rota()->name, 'description' => $this->rota()->description, 'availability_mode' => $this->rota()->availability_mode->value])
                    ->schema([
                        TextInput::make('name')->required()->maxLength(120),
                        Textarea::make('description')->maxLength(1000),
                        Select::make('availability_mode')
                            ->label('Availability')
                            ->helperText('Switching keeps every answer. In unavailable-only, Available reads as Not set until you switch back.')
                            ->options(collect(AvailabilityMode::cases())->mapWithKeys(fn (AvailabilityMode $m) => [$m->value => $m->label()])->all())
                            ->required()
                            ->selectablePlaceholder(false),
                    ])
                    ->action(function (array $data): void {
                        $rota = $this->guard();
                        app(RotaBuilder::class)->updateDetails($rota, $data['name'], $data['description'] ?? null);
                        $rota->update(['availability_mode' => AvailabilityMode::from($data['availability_mode'])]);
                        Notification::make()->title('Settings saved')->success()->send();
                    }),
                Action::make('delete')
                    ->label('Delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => $this->canManageRotas())
                    ->authorize(fn (): bool => $this->canManageRotas())
                    ->requiresConfirmation()
                    ->modalDescription('This permanently deletes the rota, its dates and its share links. Nobody will be emailed or notified.')
                    ->action(function (): void {
                        app(RotaPublisher::class)->delete($this->guard(), false);
                        $this->redirect($this->backUrl());
                    }),
                Action::make('deleteAndNotify')
                    ->label('Delete and notify')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => $this->canManageRotas() && $this->rota()->isPublished())
                    ->authorize(fn (): bool => $this->canManageRotas())
                    ->requiresConfirmation()
                    ->modalDescription('This permanently deletes the rota, its dates and its share links. Everyone with an account who is on the published rota is emailed and notified that it has been withdrawn.')
                    ->action(function (): void {
                        app(RotaPublisher::class)->delete($this->guard(), true);
                        $this->redirect($this->backUrl());
                    }),
            ])->icon('heroicon-m-ellipsis-vertical')->label('More')->iconButton()->visible(fn (): bool => $this->canManageRotas()),
        ];
    }

    public function backUrl(): string
    {
        return SectionRotasPage::getUrl(['slug' => $this->sectionSlug]);
    }
}
