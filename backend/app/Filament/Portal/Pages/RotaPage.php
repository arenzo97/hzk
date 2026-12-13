<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class RotaPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.rota';

    #[Locked]
    public string $sectionSlug = '';

    #[Locked]
    public int $rotaId = 0;

    #[Url(as: 'tab')]
    public string $tab = '';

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

        if (! array_key_exists($this->tab, $this->tabs())) {
            $this->tab = array_key_first($this->tabs());
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->rota()->name;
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

    /** @return array<string, string> */
    public function tabs(): array
    {
        if ($this->canManageRotas()) {
            return ['calendar' => 'Calendar', 'availability' => 'Availability', 'build' => 'Build'];
        }

        return ['availability' => 'Availability'];
    }

    public function selectTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->tab = $tab;
        }
    }

    public function backUrl(): string
    {
        return SectionRotasPage::getUrl(['slug' => $this->sectionSlug]);
    }
}
