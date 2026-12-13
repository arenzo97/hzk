<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Sections\SectionPages;
use Illuminate\Support\Collection;
use Filament\Pages\Page;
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

    public function websiteUrl(\App\Models\Page $page): string
    {
        return app(SectionPages::class)->urlFor($page);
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
}
