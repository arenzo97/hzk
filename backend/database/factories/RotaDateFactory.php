<?php

namespace Database\Factories;

use App\Models\CalendarEntry;
use App\Models\Rota;
use App\Models\RotaDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaDate>
 */
class RotaDateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'rota_id' => Rota::factory(),
            'calendar_entry_id' => fn (array $attributes) => $this->entryFor((int) $attributes['rota_id'], null, null),
        ];
    }

    /** On a new entry with this date (and title), linked to the rota's section. */
    public function on(string $date, ?string $title = null): static
    {
        return $this->state(fn () => [
            'calendar_entry_id' => fn (array $attributes) => $this->entryFor((int) $attributes['rota_id'], $date, $title),
        ]);
    }

    private function entryFor(int $rotaId, ?string $date, ?string $title): int
    {
        $entry = CalendarEntry::factory()->create(array_filter(['date' => $date, 'title' => $title]));
        $entry->sections()->attach(Rota::query()->whereKey($rotaId)->value('portal_section_id'));

        return $entry->getKey();
    }
}
