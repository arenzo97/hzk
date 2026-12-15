<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\CalendarEntry;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarDirectory;
use App\Portal\PortalTime;
use App\Portal\Sections\SectionDirectory;
use Filament\Pages\Dashboard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/** The portal's dashboard: what's coming up in the person's own sections, then a card for every section they can see. */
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

    /** @return Collection<int, PortalSection> */
    public function sections(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->visibleTo($user);
    }

    public const UPCOMING_DAYS = 28;

    public const UPCOMING_LIMIT = 8;

    /** @return list<array{entry: CalendarEntry, sections: list<PortalSection>, you: list<string>}>|null null hides the card */
    public function upcoming(): ?array
    {
        /** @var User $user */
        $user = auth()->user();
        $today = PortalTime::today();

        return app(CalendarDirectory::class)->upcomingForUser($user, $today, $today->addDays(self::UPCOMING_DAYS), self::UPCOMING_LIMIT);
    }
}
