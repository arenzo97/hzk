<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\Page as WebsitePage;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\SiteSetting;
use App\Models\User;
use App\Portal\Calendar\CalendarModules;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Sections\SectionPages;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class SectionPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.section';

    #[Locked]
    public string $sectionSlug = '';

    #[Url(as: 'tab')]
    public ?string $tab = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/sections/{slug}';
    }

    /** A calendar entry to open on arrival (?entry=, from the portal home), checked by SectionCalendar. */
    #[Url(as: 'entry')]
    public ?string $openEntry = null;

    /** Old ?tab=calendar-settings links land on the calendar with its settings panel open (managers only). */
    #[Locked]
    public bool $openSettings = false;

    public function mount(string $slug): void
    {
        $this->sectionSlug = $slug;
        $this->section();
        $this->openSettings = $this->tab === 'calendar-settings' && $this->canManageCalendarModules();
        $this->resetInvalidTab();
    }

    /** @return array<string, string> the tabs this viewer gets: the website when it has pages, always the calendar */
    public function tabs(): array
    {
        $tabs = [];

        if ($this->websitePages()->isNotEmpty()) {
            $tabs['website'] = $this->websiteTabLabel();
        }

        $tabs['calendar'] = 'Calendar';

        return $tabs;
    }

    public function websiteTabLabel(): string
    {
        $name = trim((string) SiteSetting::current()->site_name);

        if ($name !== '') {
            return $name;
        }

        $host = parse_url((string) config('portal.site_url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'Website';
    }

    public function openEntryId(): ?int
    {
        return is_string($this->openEntry) && ctype_digit($this->openEntry) ? (int) $this->openEntry : null;
    }

    public function updatedTab(): void
    {
        $this->openEntry = null;
        $this->resetInvalidTab();
    }

    public function selectTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->tab = $tab;
            $this->openEntry = null;
        }
    }

    private function resetInvalidTab(): void
    {
        $tabs = $this->tabs();

        if ($this->tab === null || ! array_key_exists($this->tab, $tabs)) {
            $this->tab = array_key_first($tabs);
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->section()->name;
    }

    /** @return array<string|int, string> Home > Section (url => label; an int key renders as the unlinked current page) */
    public function getBreadcrumbs(): array
    {
        return [Home::getUrl() => 'Home', $this->section()->name];
    }

    public function section(): PortalSection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->findForUser($user, $this->sectionSlug);
    }

    /** @return Collection<int, WebsitePage> */
    public function websitePages(): Collection
    {
        return app(SectionPages::class)->visibleFor($this->section());
    }

    /** @return Collection<int, WebsitePage> */
    public function postsOf(WebsitePage $collection): Collection
    {
        return app(SectionPages::class)->latestPosts($collection);
    }

    /** @return array<int, array<string, mixed>> */
    public function facebookPostsOf(WebsitePage $page): array
    {
        return app(SectionPages::class)->facebookPostsFor($page);
    }

    private function post(array $arguments): WebsitePage
    {
        return app(SectionPages::class)->findPost($this->section(), (int) ($arguments['post'] ?? 0));
    }

    public function openPostAction(): Action
    {
        return Action::make('openPost')
            ->modalWidth(Width::FiveExtraLarge)
            ->slideOver(false)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->mountUsing(fn (array $arguments) => $this->post($arguments))
            ->modalHeading(fn (array $arguments) => $this->post($arguments)->title)
            ->modalContent(fn (array $arguments) => view('filament.portal.partials.post', [
                'post' => $this->post($arguments),
            ]));
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('members')
                ->label('Members')
                ->icon('heroicon-o-users')
                ->url(fn (): string => $this->membersUrl())
                ->visible(fn (): bool => $this->canManageMembers()),
            Action::make('rotas')
                ->label('Rotas')
                ->icon('heroicon-o-calendar-days')
                ->url(fn (): string => $this->rotasUrl())
                ->visible(fn (): bool => $this->canManageRotas() || $this->visibleRotas()->isNotEmpty()),
        ];
    }

    public function canManageMembers(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->canManageMembers($user, $this->section());
    }

    public function canManageCalendarModules(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return app(CalendarModules::class)->canManage($user, $this->section());
    }

    public function membersUrl(): string
    {
        return SectionMembersPage::getUrl(['slug' => $this->sectionSlug]);
    }

    public function canManageRotas(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->canManageRotas($user, $this->section());
    }

    /** @return Collection<int, Rota> */
    public function visibleRotas(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(RotaDirectory::class)->visibleTo($user, $this->section());
    }

    public function rotasUrl(): string
    {
        return SectionRotasPage::getUrl(['slug' => $this->sectionSlug]);
    }
}
