<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvitationRecipient>
 */
class InvitationRecipientFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invitation_id' => Invitation::factory(),
            'corporation_id' => fn (array $attributes) => Invitation::find($attributes['invitation_id'])->corporation_id,
            'customer_id' => fn (array $attributes) => Customer::factory()->create([
                'corporation_id' => $attributes['corporation_id'],
            ])->id,
            'address' => fake()->streetAddress(),
        ];
    }
}
