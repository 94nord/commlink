<?php

namespace Database\Factories;

use App\Enums\TagColor;
use App\Models\Corporation;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tag>
 */
class TagFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'corporation_id' => Corporation::factory(),
            'project_id' => null,
            'name' => ucfirst(fake()->unique()->word()),
            'color' => fake()->randomElement(TagColor::cases()),
        ];
    }
}
