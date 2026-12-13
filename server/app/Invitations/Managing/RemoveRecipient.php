<?php

namespace App\Invitations\Managing;

use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Invitations\Booking\BookingLines;
use App\Invitations\Booking\CancelBooking;
use App\Models\InvitationRecipient;
use App\Models\User;
use App\Support\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a recipient off an invitation that has gone out (slice 6). The row
 * is kept and marked removed (decided 2026-12-11): their link stops
 * working, a booking they had is cancelled and its time freed, and the
 * email in their conversation keeps its chip. Nothing is sent to them — the
 * link a message would carry no longer opens.
 *
 * A draft's recipients are edited in the form instead.
 */
class RemoveRecipient
{
    public function __construct(
        private readonly CancelBooking $cancelBooking,
        private readonly BookingLines $lines,
    ) {}

    public function handle(InvitationRecipient $recipient, User $user): void
    {
        DB::transaction(function () use ($recipient, $user) {
            $recipient = InvitationRecipient::query()->lockForUpdate()->findOrFail($recipient->id);
            $recipient->load(['invitation.corporation', 'invitation.bookingSchedule', 'customer']);

            if ($recipient->invitation->status === InvitationStatus::Draft) {
                throw ValidationException::withMessages(['recipient' => __('invitations.not_sent')]);
            }

            if ($recipient->status === InvitationRecipientStatus::Removed) {
                return;
            }

            $booking = $recipient->liveBooking()->first();

            if ($booking !== null) {
                $this->cancelBooking->handle($booking, $user);
            }

            $recipient->update(['status' => InvitationRecipientStatus::Removed]);

            $this->lines->write($recipient, $booking === null ? 'removed' : 'removed_booked', $booking?->starts_at, $user);

            EventRecorder::record($recipient->invitation->corporation, 'invitation.recipient_removed', subject: $recipient->invitation, actor: $user, payload: [
                'recipient_id' => $recipient->id,
                'booking_id' => $booking?->id,
            ]);
        });
    }
}
