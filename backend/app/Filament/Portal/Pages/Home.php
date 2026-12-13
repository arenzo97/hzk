<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use Filament\Pages\Dashboard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/** The portal's dashboard: a card for every section the person can see. */
class Home extends Dashboard
{
    // Keeps Filament's home route name (pages.dashboard), which the brand link and PortalHosts use.
    protected static ?string $slug = 'dashboard';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.home';

    public function getTitle(): string|Htmlable
    {
        return 'Welcome, '.auth()->user()?->first_name;
    }

    /** @return Collection<int, \App\Models\PortalSection> */
    public function sections(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->visibleTo($user);
    }
}
