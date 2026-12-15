<?php

namespace Database\Factories;

use App\Models\CalendarSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarSeries>
 */
class CalendarSeriesFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'venue' => null,
            'starts_at' => null,
            'ends_at' => null,
            'rule' => ['freq' => 'weekly', 'interval' => 1, 'weekday' => 7],
            'starts_on' => now()->format('Y-m-d'),
            'until' => null,
            'owner_section_id' => null,
        ];
    }
}
