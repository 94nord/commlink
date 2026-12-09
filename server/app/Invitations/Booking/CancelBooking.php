<?php

namespace App\Invitations\Booking;

use App\Models\Booking;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancel a booking, freeing its time at once. The row is kept as history.
 *
 * A recipient cannot cancel within the notice; an admin ($user) always can.
 * Cancelling twice is not an error.
 */
class CancelBooking
{
    public function handle(Booking $booking, ?User $user = null): Booking
    {
        return DB::transaction(function () use ($booking, $user) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($booking->cancelled_at !== null) {
                return $booking;
            }

            $notBefore = CarbonImmutable::now()->addHours($booking->schedule->notice_hours);

            if ($user === null && $booking->starts_at->lt($notBefore)) {
                throw ValidationException::withMessages(['booking' => __('invitations.within_notice')]);
            }

            $booking->update(['cancelled_at' => CarbonImmutable::now()->utc()]);

            EventRecorder::record($booking->schedule->invitation->corporation, 'booking.cancelled', subject: $booking, actor: $user, payload: [
                'recipient_id' => $booking->invitation_recipient_id,
                'staff_id' => $booking->staff_id,
                'starts_at' => $booking->starts_at->toIso8601String(),
            ]);

            return $booking;
        });
    }
}
