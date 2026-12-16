<?php

namespace App\Invitations\Managing;

use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Invitations\Booking\BookingLines;
use App\Invitations\Booking\BookTime;
use App\Invitations\Booking\CancelBooking;
use App\Jobs\SendBookingConfirmation;
use App\Models\Booking;
use App\Models\InvitationRecipient;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The firm's end of a booking, from the invitation's calendar (slice 6 of
 * docs/invitations-plan.md): book a recipient, move them, give them another
 * inspector, cancel.
 *
 * BookTime and CancelBooking hold the rules; an admin is bound by none of
 * the recipient's limits — not the notice, the deadline or a closed
 * invitation (decision 15) — only by nobody being in two places at once,
 * and by time itself: nothing is booked or moved to a start already past.
 * Each change is a line in the recipient's conversation naming who did it,
 * and, when $notify is on (decision 26, ticked by default), the same fixed
 * confirmation the recipient would get had they done it themselves.
 */
class AdminBooking
{
    public function __construct(
        private readonly BookTime $bookTime,
        private readonly CancelBooking $cancelBooking,
        private readonly BookingLines $lines,
    ) {}

    /**
     * Books the recipient, or moves the booking they have. $staff null lets
     * the least-booked free inspector take it.
     */
    public function book(
        InvitationRecipient $recipient,
        CarbonImmutable $startsAt,
        User $user,
        bool $notify,
        ?int $minutes = null,
        ?Staff $staff = null,
    ): Booking {
        $this->refuseUnlessBookable($recipient);

        if ($startsAt->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw ValidationException::withMessages(['starts_at' => __('invitations.in_the_past')]);
        }

        $booking = DB::transaction(function () use ($recipient, $startsAt, $user, $notify, $minutes, $staff) {
            $current = $recipient->liveBooking()->first();
            $booking = $this->bookTime->asAdmin($recipient, $startsAt, $user, $minutes, $staff);
            $kind = $current === null ? 'created' : 'changed';

            $this->lines->write($recipient, 'admin_'.$kind, $booking->starts_at, $user);

            if ($notify) {
                SendBookingConfirmation::dispatch($recipient->id, $kind, $booking->starts_at->toIso8601String())->afterCommit();
            }

            return $booking;
        });

        return $booking->refresh();
    }

    public function cancel(Booking $booking, User $user, bool $notify): Booking
    {
        return DB::transaction(function () use ($booking, $user, $notify) {
            $wasLive = $booking->cancelled_at === null;
            $booking = $this->cancelBooking->handle($booking, $user);

            // Cancelling twice is not an error, but it is not news either.
            if (! $wasLive) {
                return $booking;
            }

            $recipient = $booking->recipient;

            $this->lines->write($recipient, 'admin_cancelled', $booking->starts_at, $user);

            if ($notify) {
                SendBookingConfirmation::dispatch($recipient->id, 'cancelled', $booking->starts_at->toIso8601String())->afterCommit();
            }

            return $booking;
        });
    }

    private function refuseUnlessBookable(InvitationRecipient $recipient): void
    {
        if ($recipient->invitation->status === InvitationStatus::Draft) {
            throw ValidationException::withMessages(['recipient_id' => __('invitations.not_sent')]);
        }

        if ($recipient->status === InvitationRecipientStatus::Removed) {
            throw ValidationException::withMessages(['recipient_id' => __('invitations.recipient_removed')]);
        }
    }
}
