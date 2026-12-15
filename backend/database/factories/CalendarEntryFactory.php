<?php

namespace Database\Factories;

use App\Enums\CalendarEntryType;
use App\Models\CalendarEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarEntry>
 */
class CalendarEntryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => CalendarEntryType::Event,
            'date' => fake()->dateTimeBetween('+1 week', '+1 year')->format('Y-m-d'),
            'title' => fake()->words(3, true),
            'is_detached' => false,
        ];
    }

    public function holiday(): static
    {
        return $this->state(['type' => CalendarEntryType::Holiday]);
    }
}
