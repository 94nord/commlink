<?php

namespace App\Invitations\Booking;

use App\Models\BookingSchedule;
use App\Models\Invitation;

/**
 * Writes a schedule's rules from the form's schedule part, replacing its
 * staff, days and breaks whole. Bookings are never touched: they are real
 * times, not slots, and stay where they are whatever the rules become
 * (docs/invitations-plan.md, decisions 11 and 15).
 *
 * Shared by a draft being saved (SaveDraft) and a sent invitation's rules
 * being edited (EditSchedule).
 */
class ScheduleWriter
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function write(Invitation $invitation, ?BookingSchedule $schedule, array $data): BookingSchedule
    {
        $attributes = [
            'visit_minutes' => $data['visit_minutes'],
            'gap_minutes' => $data['gap_minutes'],
            'rounding_minutes' => $data['rounding_minutes'],
            'notice_hours' => $data['notice_hours'],
        ];

        $schedule = $schedule !== null
            ? tap($schedule)->update($attributes)
            : $invitation->bookingSchedule()->create($attributes);

        $schedule->staff()->sync(collect($data['staff_ids'])
            ->values()
            ->mapWithKeys(fn ($staffId, $position) => [(int) $staffId => ['position' => $position]])
            ->all());

        $schedule->days()->delete();
        foreach ($data['days'] as $day) {
            $schedule->days()->create([
                'staff_id' => $day['staff_id'] ?? null,
                'date' => $day['date'],
                'starts_at' => $day['starts_at'],
                'ends_at' => $day['ends_at'],
            ]);
        }

        $schedule->breaks()->delete();
        foreach ($data['breaks'] as $break) {
            $schedule->breaks()->create([
                'staff_id' => $break['staff_id'] ?? null,
                'date' => $break['date'] ?? null,
                'starts_at' => $break['starts_at'],
                'ends_at' => $break['ends_at'],
            ]);
        }

        return $schedule->unsetRelation('staff')->unsetRelation('days')->unsetRelation('breaks');
    }
}
