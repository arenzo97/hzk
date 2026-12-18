<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Enums\AvailabilityMode;
use App\Enums\AvailabilityStatus;
use App\Models\Person;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Managers' availability answers. "By date" (default): counts per date, names on demand.
 * "By person": a people x dates grid for one month, filtered by name and tag, in a contained scroll box.
 */
class RotaAvailabilityTable extends Component
{
    private const VIEWS = ['date', 'person'];

    #[Locked]
    public int $rotaId = 0;

    #[Url(as: 'answers')]
    public string $view = 'date';

    public bool $showPast = false;

    /** @var list<int> Rota date ids whose names are shown in the By date view. */
    public array $open = [];

    public string $search = '';

    public string $tag = '';

    /** Y-m of the month shown in the By person view; empty for the default. */
    public string $month = '';

    public function mount(int $rotaId): void
    {
        $this->rotaId = $rotaId;
        $this->rota();
    }

    private function rota(): Rota
    {
        /** @var User $user */
        $user = auth()->user();

        $rota = Rota::query()->with('section')->find($this->rotaId);
        abort_if($rota === null, 404);

        $section = app(SectionDirectory::class)->findForUser($user, $rota->section->slug);
        abort_unless(app(SectionDirectory::class)->canManageRotas($user, $section), 403);

        return $rota;
    }

    public function setView(string $view): void
    {
        $this->view = in_array($view, self::VIEWS, true) ? $view : 'date';
    }

    public function toggleDate(int $dateId): void
    {
        $this->rota();

        $this->open = in_array($dateId, $this->open, true)
            ? array_values(array_diff($this->open, [$dateId]))
            : [...$this->open, $dateId];
    }

    public function render(): View
    {
        $rota = $this->rota();
        $this->view = in_array($this->view, self::VIEWS, true) ? $this->view : 'date';
        $dates = $rota->dates()->get();

        $data = [
            'rota' => $rota,
            'dates' => $dates,
            'unavailableOnly' => $rota->availability_mode === AvailabilityMode::UnavailableOnly,
            'memberCount' => $this->memberIds($rota)->count(),
        ];

        return view('livewire.portal.rota-availability-table', $data + ($this->view === 'person'
            ? $this->byPerson($rota, $dates)
            : $this->byDate($rota, $dates, $data['memberCount'])));
    }

    /** @return Builder person ids in the rota's section */
    private function memberIds(Rota $rota): Builder
    {
        return DB::table('portal_section_person')->where('portal_section_id', $rota->portal_section_id)->select('person_id');
    }

    /**
     * @param  Collection<int, RotaDate>  $dates
     * @return array<string, mixed>
     */
    private function byDate(Rota $rota, Collection $dates, int $memberCount): array
    {
        $today = PortalTime::today()->format('Y-m-d');
        $shown = $this->showPast ? $dates : $dates->filter(fn (RotaDate $d) => $d->date !== null && $d->date->format('Y-m-d') >= $today)->values();
        $service = app(RotaAvailability::class);

        $counts = [];
        $rows = Answer::query()
            ->whereIn('rota_date_id', $shown->modelKeys())
            ->whereIn('person_id', $this->memberIds($rota))
            ->selectRaw('rota_date_id, status, count(*) as n')
            ->groupBy('rota_date_id', 'status')
            ->toBase()
            ->get();

        foreach ($shown as $date) {
            $counts[$date->id] = ['available' => 0, 'unavailable' => 0];
        }

        foreach ($rows as $row) {
            $status = $service->effective($rota, AvailabilityStatus::from((string) $row->status));
            if ($status !== null) {
                $counts[$row->rota_date_id][$status->value] += (int) $row->n;
            }
        }

        foreach ($counts as $id => $c) {
            $counts[$id]['none'] = $memberCount - $c['available'] - $c['unavailable'];
        }

        $openIds = array_values(array_intersect($this->open, $shown->modelKeys()));
        $names = [];

        if ($openIds !== []) {
            $members = $rota->section->members()->orderBy('people.first_name')->orderBy('people.last_name')->get(['people.id', 'people.first_name', 'people.last_name']);
            $answers = Answer::query()->whereIn('rota_date_id', $openIds)->get(['rota_date_id', 'person_id', 'status'])
                ->groupBy('rota_date_id');

            foreach ($openIds as $id) {
                $byPerson = $answers->get($id, collect())->mapWithKeys(fn (Answer $a) => [$a->person_id => $service->effective($rota, $a->status)?->value]);
                $names[$id] = ['available' => [], 'unavailable' => [], 'none' => []];

                foreach ($members as $member) {
                    $names[$id][$byPerson->get($member->id) ?? 'none'][] = $member->name;
                }
            }
        }

        return ['shown' => $shown, 'counts' => $counts, 'names' => $names];
    }

    /**
     * @param  Collection<int, RotaDate>  $dates
     * @return array<string, mixed>
     */
    private function byPerson(Rota $rota, Collection $dates): array
    {
        $months = $dates->filter(fn (RotaDate $d) => $d->date !== null)
            ->mapWithKeys(fn (RotaDate $d) => [$d->date->format('Y-m') => $d->date->format('F Y')])
            ->all();

        if (! isset($months[$this->month])) {
            $today = PortalTime::today()->format('Y-m-d');
            $next = $dates->first(fn (RotaDate $d) => $d->date !== null && $d->date->format('Y-m-d') >= $today);
            $this->month = $next?->date->format('Y-m') ?? (string) array_key_last($months);
        }

        $monthDates = $dates->filter(fn (RotaDate $d) => $d->date?->format('Y-m') === $this->month)->values();

        $search = mb_strtolower(trim($this->search));
        $people = $rota->section->members()
            ->when($search !== '', fn ($q) => $q->whereRaw("lower(people.first_name || ' ' || people.last_name) like ?", ['%'.$search.'%']))
            ->when($this->tag !== '', fn ($q) => $q->whereJsonContains('portal_section_person.tags', $this->tag))
            ->orderBy('people.first_name')->orderBy('people.last_name')
            ->get(['people.id', 'people.first_name', 'people.last_name']);

        $service = app(RotaAvailability::class);
        $answers = $monthDates->isEmpty() || $people->isEmpty() ? collect() : Answer::query()
            ->whereIn('rota_date_id', $monthDates->modelKeys())
            ->whereIn('person_id', $people->modelKeys())
            ->get(['rota_date_id', 'person_id', 'status'])
            ->mapWithKeys(fn (Answer $a) => [$a->rota_date_id.'-'.$a->person_id => $service->effective($rota, $a->status)]);

        return [
            'months' => $months,
            'monthDates' => $monthDates,
            'people' => $people,
            'answers' => $answers,
            'tags' => $this->memberTags($rota),
            // "Ada Lovelace: Sunday 6 December, Morning, Available"
            'cellName' => fn (Person $person, RotaDate $date, ?AvailabilityStatus $status): string => $person->name.': '.$service->entryName($date->entry).', '.$service->answerLabel($rota, $status),
        ];
    }

    /** @return list<string> distinct membership tags in the section, A to Z */
    private function memberTags(Rota $rota): array
    {
        $all = [];

        foreach (DB::table('portal_section_person')->where('portal_section_id', $rota->portal_section_id)->pluck('tags') as $json) {
            $all = array_merge($all, (array) json_decode((string) $json, true));
        }

        $tags = array_values(array_unique(array_filter(array_map(fn ($t) => is_scalar($t) ? mb_strtolower(trim((string) $t)) : '', $all))));
        sort($tags);

        return $tags;
    }
}
