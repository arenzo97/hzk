<?php

namespace Database\Factories;

use App\Enums\RotaStatus;
use App\Models\PortalSection;
use App\Models\Rota;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rota>
 */
class RotaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'portal_section_id' => PortalSection::factory(),
            'name' => fake()->words(2, true),
            'description' => null,
            'status' => RotaStatus::Draft,
            'availability_open' => false,
        ];
    }

    public function published(): static
    {
        return $this->state(['status' => RotaStatus::Published, 'published_at' => now()]);
    }
}
