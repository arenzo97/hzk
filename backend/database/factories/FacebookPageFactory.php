<?php

namespace Database\Factories;

use App\Models\FacebookPage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FacebookPage>
 */
class FacebookPageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'graph_id' => (string) fake()->unique()->numerify('1##############'),
            'name' => fake()->company(),
            'label' => null,
            'link' => fake()->url(),
            'access_token' => fake()->sha256(),
        ];
    }

    public function unavailable(): static
    {
        return $this->state(['access_token' => null]);
    }
}
