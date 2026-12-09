<?php

namespace Database\Factories;

use App\Enums\InvitationStatus;
use App\Models\Corporation;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'corporation_id' => Corporation::factory(),
            'title' => 'Inspektion, '.fake()->streetName(),
            'status' => InvitationStatus::Draft,
            'action' => 'booking',
        ];
    }

    public function sent(): static
    {
        return $this->state(fn () => [
            'status' => InvitationStatus::Sent,
            'sent_at' => now(),
        ]);
    }
}
