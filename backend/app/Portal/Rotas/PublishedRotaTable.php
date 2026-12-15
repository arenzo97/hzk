<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\Rota;
use App\Portal\PortalTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** The latest published snapshot of a rota laid out as dates x roles. Never reads the live draft. */
final class PublishedRotaTable
{
    /**
     * @param  list<string>  $roles  column headings, in role order
     * @param  Collection<int, array{date: CarbonInterface, label: ?string, cells: array<string, list<array{name: string, person_id: ?int, note: ?string}>>, future: bool}>  $rows
     */
    public function __construct(public readonly array $roles, public readonly Collection $rows) {}

    public static function for(Rota $rota): self
    {
        $today = PortalTime::today()->format('Y-m-d');
        $assignments = $rota->publishedAssignments()->with('person:id,first_name,last_name')->orderBy('date')->orderBy('rota_date_id')->orderBy('role_sort')->get();

        $roles = $assignments->sortBy('role_sort')->map(fn ($a): string => (string) $a->role_name)->unique()->values()->all();

        // One row per covered entry (a day can have two); rows whose rota date has gone group by date and label.
        $rows = $assignments->groupBy(fn ($a): string => $a->date->format('Y-m-d').'|'.($a->rota_date_id ?? 'gone:'.$a->label))->map(function (Collection $day) use ($today): array {
            $first = $day->first();
            $date = $first->date->format('Y-m-d');

            return [
                'date' => $first->date,
                'label' => $first->label,
                'cells' => $day->groupBy(fn ($a): string => (string) $a->role_name)
                    ->map(fn (Collection $in): array => $in->map(fn ($a): array => ['name' => (string) ($a->person?->name ?? $a->person_name), 'person_id' => $a->person_id, 'note' => $a->note])->values()->all())
                    ->all(),
                'future' => $date >= $today,
            ];
        })->values();

        return new self($roles, $rows);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function upcoming(): Collection
    {
        return $this->rows->where('future', true)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function past(): Collection
    {
        return $this->rows->where('future', false)->reverse()->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function mine(int $personId): Collection
    {
        return $this->upcoming()->filter(fn (array $row): bool => collect($row['cells'])->flatten(1)->contains('person_id', $personId))->values();
    }
}
