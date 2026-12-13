<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Sections\SectionPages;
use Illuminate\Support\Collection;
use App\Models\Page as WebsitePage;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Locked;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

class SectionPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.section';

    #[Locked]
    public string $sectionSlug = '';

    public static function getRoutePath(Panel $panel): string
    {
        return '/sections/{slug}';
    }

    public function mount(string $slug): void
    {
        $this->sectionSlug = $slug;
        $this->section();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->section()->name;
    }

    public function section(): PortalSection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->findForUser($user, $this->sectionSlug);
    }

    /** @return Collection<int, \App\Models\Page> */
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

    /** @return Collection<int, \App\Models\Rota> */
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
