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
use Livewire\Attributes\Url;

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

    public const UPCOMING_STEP = 8;

    public const RANGES = [
        'week' => 'This week',
        '4w' => '4 weeks',
        '8w' => '8 weeks',
    ];

    #[Url(as: 'upcoming')]
    public string $range = '4w';

    public int $shown = self::UPCOMING_STEP;

    public function mount(): void
    {
        $this->normaliseRange();
    }

    public function updatedRange(): void
    {
        $this->normaliseRange();
        $this->shown = self::UPCOMING_STEP;
    }

    public function showMore(): void
    {
        $this->shown += self::UPCOMING_STEP;
    }

    private function normaliseRange(): void
    {
        if (! array_key_exists($this->range, self::RANGES)) {
            $this->range = '4w';
        }
    }

    /** What the status region says after the range changes or "Show more", e.g. "5 entries in the next 4 weeks". */
    public function rangeSummary(int $count): string
    {
        if ($count === 0) {
            return $this->rangeEmptyText();
        }

        return $count.' '.($count === 1 ? 'entry' : 'entries').' '.match ($this->range) {
            'week' => 'this week',
            '8w' => 'in the next 8 weeks',
            default => 'in the next 4 weeks',
        };
    }

    public function rangeEmptyText(): string
    {
        return match ($this->range) {
            'week' => 'Nothing coming up this week.',
            '8w' => 'Nothing coming up in the next 8 weeks.',
            default => 'Nothing coming up in the next 4 weeks.',
        };
    }

    /** @return array{0: list<array{entry: CalendarEntry, sections: list<PortalSection>, you: list<string>}>, 1: bool}|null [entries to show, whether more exist]; null hides the card */
    public function upcoming(): ?array
    {
        /** @var User $user */
        $user = auth()->user();
        $today = PortalTime::today();
        $to = match ($this->range) {
            'week' => $today->endOfWeek()->startOfDay(),
            '8w' => $today->addDays(56),
            default => $today->addDays(28),
        };

        $found = app(CalendarDirectory::class)->upcomingForUser($user, $today, $to, $this->shown + 1);

        return $found === null ? null : [array_slice($found, 0, $this->shown), count($found) > $this->shown];
    }
}
