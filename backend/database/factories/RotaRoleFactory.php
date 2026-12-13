<?php

namespace Database\Factories;

use App\Models\Rota;
use App\Models\RotaRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaRole>
 */
class RotaRoleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'rota_id' => Rota::factory(),
            'name' => fake()->unique()->words(2, true),
            'suggested_tags' => [],
            'sort' => 0,
        ];
    }
}
