<?php

namespace Database\Factories;

use App\Models\BookingSchedule;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookingSchedule>
 */
class BookingScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invitation_id' => Invitation::factory(),
            'visit_minutes' => 45,
            'gap_minutes' => 0,
            'rounding_minutes' => 15,
            'notice_hours' => 24,
        ];
    }
}
