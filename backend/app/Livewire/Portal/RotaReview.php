<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Rotas\RotaStats;
use App\Portal\Sections\SectionDirectory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Read-only review of a rota's current draft (what publishing would send): a month calendar and an agenda of the
 * rota's dates with roles and people, a subtle warning where a role has nobody, and simple charts. Managers only.
 */
class RotaReview extends Component
{
    private const VIEWS = ['calendar', 'agenda'];

    #[Locked]
    public int $rotaId = 0;

    public string $view = 'calendar';

    public int $year = 0;

    public int $month = 0;

    public bool $showPast = false;

    public function mount(int $rotaId): void
    {
        $this->rotaId = $rotaId;
        $rota = $this->rota();

        $first = $rota->dates()->from(PortalTime::today()->format('Y-m-d'))->first()?->date ?? PortalTime::today();
        $this->year = $first->year;
        $this->month = $first->month;
    }

    /** Re-resolved on every request: the rota must be visible to the user and the user must manage the section's rotas. */
    private function rota(): Rota
    {
        /** @var User $user */
        $user = auth()->user();
        $rota = Rota::query()->with('section')->find($this->rotaId);
        abort_if($rota === null, 404);

        $section = app(SectionDirectory::class)->findForUser($user, $rota->section->slug);
        abort_unless(app(RotaDirectory::class)->visibleTo($user, $section)->contains('id', $rota->getKey()), 404);
        abort_unless(app(SectionDirectory::class)->canManageRotas($user, $section), 404);

        return $rota;
    }

    public function setView(string $view): void
    {
        if (in_array($view, self::VIEWS, true)) {
            $this->view = $view;
        }
    }

    public function updatedView(): void
    {
        if (! in_array($this->view, self::VIEWS, true)) {
            $this->view = 'calendar';
        }
    }

    public function updatedMonth(): void
    {
        if ($this->month < 1 || $this->month > 12) {
            $this->month = PortalTime::today()->month;
        }
    }

    public function updatedYear(): void
    {
        if ($this->year < 2000 || $this->year > 2100) {
            $this->year = PortalTime::today()->year;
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
        $first = CarbonImmutable::create($this->year, $this->month, 1)->addMonthsNoOverflow($by);
        $this->year = $first->year;
        $this->month = $first->month;
    }

    /**
     * Every rota date with its draft people grouped by role.
     *
     * @return list<array{
     *     id: int, date: CarbonInterface, isPast: bool, time: ?string, title: ?string,
     *     groups: list<array{role: ?string, people: list<array{name: string, note: ?string, person_id: int}>}>,
     *     missing: list<string>, warning: ?string, filled: int, total: int, people: int,
     * }>
     */
    private function items(Rota $rota): array
    {
        $roles = $rota->roles()->get(['id', 'name']);
        $today = PortalTime::today()->format('Y-m-d');

        return $rota->dates()->with('assignments.person')->get()->map(function (RotaDate $date) use ($roles, $today): array {
            $people = fn ($rows): array => $rows
                ->filter(fn (RotaAssignment $a) => $a->person !== null)
                ->sortBy(fn (RotaAssignment $a) => mb_strtolower($a->person->name))
                ->map(fn (RotaAssignment $a): array => ['name' => $a->person->name, 'note' => $a->note, 'person_id' => $a->person_id])
                ->values()->all();

            $byRole = $date->assignments->groupBy(fn (RotaAssignment $a) => $a->rota_role_id ?? 0);
            $groups = $roles->map(fn ($role): array => ['role' => $role->name, 'people' => $people($byRole->get($role->id, collect()))])->all();
            $roleless = $people($byRole->get(0, collect()));
            if ($roleless !== [] || $roles->isEmpty()) {
                $groups[] = ['role' => null, 'people' => $roleless];
            }

            // A date the builder marked complete has been accepted as it is: no warning.
            $missing = $date->completed_at !== null ? [] : ($roles->isEmpty()
                ? ($roleless === [] ? ['this date'] : [])
                : $roles->filter(fn ($role) => ! $byRole->has($role->id))->pluck('name')->values()->all());

            $entry = $date->entry;

            return [
                'id' => $date->id,
                'date' => $date->date,
                'isPast' => $date->date->format('Y-m-d') < $today,
                'time' => $entry?->starts_at ? substr((string) $entry->starts_at, 0, 5) : null,
                'title' => $date->label,
                'groups' => $groups,
                'missing' => $missing,
                'warning' => $missing === [] ? null : 'No one on '.implode(', ', $missing),
                'filled' => $roles->filter(fn ($role) => $byRole->has($role->id))->count(),
                'total' => $roles->count(),
                'people' => $date->assignments->pluck('person_id')->unique()->count(),
            ];
        })->values()->all();
    }

    /** @return list<list<array{date: CarbonImmutable, inMonth: bool, isToday: bool, isPast: bool, items: list<array<string, mixed>>}>> */
    private function weeks(array $items): array
    {
        $byDay = collect($items)->groupBy(fn (array $i) => $i['date']->format('Y-m-d'));
        $first = CarbonImmutable::create($this->year, $this->month, 1, 0, 0, 0, PortalTime::timezone());
        $start = $first->startOfWeek(CarbonInterface::MONDAY);
        $end = $first->endOfMonth()->startOfDay()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
        $today = PortalTime::today()->format('Y-m-d');

        $days = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $days[] = [
                'date' => $day,
                'inMonth' => $day->month === $this->month,
                'isToday' => $key === $today,
                'isPast' => $key < $today,
                'items' => $byDay->get($key, collect())->all(),
            ];
        }

        return array_chunk($days, 7);
    }

    public function render(): View
    {
        $rota = $this->rota();
        $items = $this->items($rota);
        $upcoming = array_values(array_filter($items, fn (array $i) => ! $i['isPast']));

        return view('livewire.portal.rota-review', [
            'rota' => $rota,
            'weeks' => $this->view === 'calendar' ? $this->weeks($items) : [],
            'monthLabel' => CarbonImmutable::create($this->year, $this->month, 1)->format('F Y'),
            'upcoming' => $upcoming,
            'past' => array_reverse(array_values(array_filter($items, fn (array $i) => $i['isPast']))),
            'stats' => app(RotaStats::class)->for($rota),
            'hasRoles' => $rota->roles()->exists(),
            'me' => auth()->user()?->person_id,
        ]);
    }
}
