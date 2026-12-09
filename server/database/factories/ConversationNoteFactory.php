<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Corporation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversationNote>
 */
class ConversationNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'corporation_id' => Corporation::factory(),
            'conversation_id' => fn (array $attributes) => Conversation::factory()
                ->create(['corporation_id' => $attributes['corporation_id']]),
            'user_id' => fn (array $attributes) => User::factory()->create([
                'corporation_id' => $attributes['corporation_id'],
            ])->id,
            'body' => fake()->sentence(),
        ];
    }
}
