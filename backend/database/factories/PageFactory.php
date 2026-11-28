<?php

namespace Database\Factories;

use App\Enums\PageTypesEnum;
use App\Models\Page;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Page>
 */
class PageFactory extends Factory
{
    public function definition(): array
    {
        $title = fake()->unique()->sentence(3);

        return [
            'user_id' => User::factory(),
            'title' => $title,
            'slug' => Str::slug($title),
            'type' => PageTypesEnum::BASIC,
            'content' => '<p>'.fake()->paragraph().'</p>',
            'published' => true,
        ];
    }

    public function collection(): static
    {
        return $this->state(['type' => PageTypesEnum::COLLECTION]);
    }

    public function draft(): static
    {
        return $this->state(['published' => false]);
    }

    public function entryOf(Page $collection): static
    {
        return $this->state(['parent_id' => $collection->id]);
    }
}
