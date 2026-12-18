<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Filament\Portal\Pages\RotaPage;
use App\Models\Person;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Portal\PortalTime;
use App\Portal\Rotas\PublishedRotaTable;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Rotas\RotaCalendar;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The trust-based public rota at /r/{token}: people without an account pick themselves, give availability and see
 * the published rota. Nothing is verified and nothing is remembered between visits. Every call re-resolves the
 * token and the person on the server; anything not live is a plain 404. Names only, never contact details or tags.
 */
#[Layout('components.portal.public-layout')]
class PublicRota extends Component
{
    use WithRateLimiting;

    #[Locked]
    public string $token = '';

    #[Locked]
    public ?int $personId = null;

    #[Locked]
    public ?string $notice = null;

    /** What the screen-reader status region says after the last pick, "Not you?" or answer. */
    #[Locked]
    public string $announcement = '';

    public int $year = 0;

    public int $month = 0;

    public function mount(string $token): void
    {
        $this->token = $token;
        $rota = $this->rota();

        $first = $this->upcomingDates($rota)->first();
        $start = $first?->date ?? PortalTime::today();
        $this->year = $start->year;
        $this->month = $start->month;
    }

    /** A live public_rota link to a rota in an active section, or a 404. */
    private function rota(): Rota
    {
        $rota = app(PublicShares::class)->resolve($this->token, PublicShares::PUBLIC_ROTA);

        abort_unless($rota instanceof Rota && $rota->section?->is_active, 404);

        return $rota;
    }

    /** @return Builder<Person> the section's people without an account */
    private function pickable(Rota $rota): Builder
    {
        return $rota->section->members()->getQuery()->select('people.*')->whereDoesntHave('user');
    }

    /** The chosen person, still an account-less member of this rota's section, or a 404. */
    private function person(Rota $rota): Person
    {
        abort_if($this->personId === null, 404);

        $person = $this->pickable($rota)->whereKey($this->personId)->first();
        abort_if($person === null, 404);

        return $person;
    }

    public function pick(int $personId): void
    {
        $this->throttle();
        $rota = $this->rota();

        abort_unless($this->pickable($rota)->whereKey($personId)->exists(), 404);

        $this->personId = $personId;
        $this->notice = null;
        $this->announcement = 'Showing availability for '.$this->person($rota)->name;
        $this->dispatch('portal-focus', id: 'public-rota-person');
    }

    public function back(): void
    {
        $this->rota();
        $this->personId = null;
        $this->notice = null;
        $this->announcement = 'Choose who you are';
        $this->dispatch('portal-focus', id: 'public-rota-who');
    }

    /** Cycles the chosen person's answer for one of this rota's dates, like the member calendar; past dates and closed collection are refused. */
    public function cycle(int $rotaDateId): void
    {
        $this->throttle();
        $rota = $this->rota();
        $person = $this->person($rota);

        $date = $rota->dates()->whereKey($rotaDateId)->first();

        if ($date === null) {
            $this->notice = 'That date is not on this rota.';
            $this->announcement = '';

            return;
        }

        try {
            $status = app(RotaAvailability::class)->cycle($date, $person, RotaAvailability::SOURCE_PUBLIC_LINK);
            $this->notice = null;
            $this->announcement = app(RotaAvailability::class)->announcement($date, $status);
        } catch (InvalidArgumentException $e) {
            $this->notice = $e->getMessage();
            $this->announcement = '';
        }
    }

    public function previousMonth(): void
    {
        $this->shiftMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->shiftMonth(1);
    }

    private function shiftMonth(int $by): void
    {
        $this->rota();
        $first = $this->monthStart()->addMonthsNoOverflow($by);
        $this->year = $first->year;
        $this->month = $first->month;
    }

    private function monthStart(): CarbonImmutable
    {
        $valid = $this->month >= 1 && $this->month <= 12 && $this->year >= 2000 && $this->year <= 2100;
        $today = PortalTime::today();

        return CarbonImmutable::create($valid ? $this->year : $today->year, $valid ? $this->month : $today->month, 1, 0, 0, 0, PortalTime::timezone());
    }

    /** @return Collection<int, RotaDate> */
    private function upcomingDates(Rota $rota): Collection
    {
        $today = PortalTime::today()->format('Y-m-d');

        return $rota->dates()->get()->filter(fn (RotaDate $d): bool => $d->date->format('Y-m-d') >= $today)->values();
    }

    private function throttle(): void
    {
        try {
            $this->rateLimit(60);
        } catch (TooManyRequestsException) {
            abort(429);
        }
    }

    public function render(): View
    {
        $rota = $this->rota();
        $person = $this->personId === null ? null : $this->person($rota);
        $month = $this->monthStart();

        return view('livewire.portal.public-rota', [
            'rota' => $rota,
            'person' => $person,
            'people' => $person === null ? $this->pickable($rota)->orderBy('first_name')->orderBy('last_name')->orderBy('people.id')->get(['people.id', 'people.first_name', 'people.last_name']) : collect(),
            'signInUrl' => RotaPage::urlFor($rota->section, $rota),
            'weeks' => $person ? app(RotaCalendar::class)->month($rota, $month->year, $month->month) : [],
            'monthLabel' => $month->format('F Y'),
            'announcement' => $this->announcement,
            'answers' => $person ? app(RotaAvailability::class)->forMember($rota, $person) : [],
            'canAnswer' => $person !== null && $rota->availability_open,
            'table' => $person && $rota->isPublished() ? PublishedRotaTable::for($rota) : null,
        ])->title($rota->name);
    }
}
