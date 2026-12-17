<?php

namespace Database\Factories;

use App\Enums\CaseFileStatus;
use App\Models\CaseFile;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CaseFile>
 */
class CaseFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            // Always the customer's own corporation: a sag can never sit in
            // one firm with a customer from another.
            'corporation_id' => fn (array $attributes) => Customer::find($attributes['customer_id'])->corporation_id,
            'title' => fake()->sentence(3),
            'reference' => null,
            'address' => fake()->streetAddress(),
            'status' => CaseFileStatus::Open,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => CaseFileStatus::Closed,
            'closed_at' => now(),
        ]);
    }
}
