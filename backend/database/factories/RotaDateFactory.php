<?php

namespace Database\Factories;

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
            'date' => fake()->unique()->dateTimeBetween('+1 week', '+2 years')->format('Y-m-d'),
            'label' => null,
            'notes' => null,
        ];
    }
}
