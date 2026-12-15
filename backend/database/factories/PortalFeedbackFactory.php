<?php

namespace Database\Factories;

use App\Enums\FeedbackStatus;
use App\Models\PortalFeedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PortalFeedback>
 */
class PortalFeedbackFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'subject' => fake()->sentence(4),
            'message' => fake()->paragraph(),
            'status' => FeedbackStatus::New,
        ];
    }

    public function resolved(): static
    {
        return $this->state(fn () => [
            'status' => FeedbackStatus::Resolved,
            'resolved_at' => now(),
            'resolved_by' => User::factory(),
        ]);
    }
}
