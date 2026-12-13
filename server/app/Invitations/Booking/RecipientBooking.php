<?php

namespace App\Invitations\Booking;

use App\Enums\InvitationStatus;
use App\Jobs\SendBookingConfirmation;
use App\Models\Booking;
use App\Models\InvitationRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The recipient's own end of a booking, behind their link (slice 5 of
 * docs/invitations-plan.md).
 *
 * BookTime and CancelBooking hold the rules every booking obeys; this adds
 * what only applies to the person holding the link — nothing after the
 * deadline, nothing on a closed invitation (decisions 21 and 22) — and what
 * follows from them acting: a line in their conversation for the firm to see
 * (decision 5) and the fixed confirmation email (decision 25). Both are
 * quiet: they never move the conversation or start an Afventer clock
 * (decision 6). If the recipient wants something, they reply.
 */
class RecipientBooking
{
    public const OPEN = 'open';

    public const AFTER_DEADLINE = 'after_deadline';

    public const CLOSED = 'closed';

    public function __construct(
        private readonly BookTime $bookTime,
        private readonly CancelBooking $cancelBooking,
        private readonly BookingLines $lines,
    ) {}

    /**
     * Whether the link can still change anything.
     */
    public function state(InvitationRecipient $recipient): string
    {
        $invitation = $recipient->invitation;

        if ($invitation->status === InvitationStatus::Closed) {
            return self::CLOSED;
        }

        if ($invitation->deadline_at !== null && $invitation->deadline_at->isPast()) {
            return self::AFTER_DEADLINE;
        }

        return self::OPEN;
    }

    /**
     * Books a time, or moves the one they have.
     */
    public function book(InvitationRecipient $recipient, CarbonImmutable $startsAt): Booking
    {
        $this->refuseUnlessOpen($recipient);

        $booking = DB::transaction(function () use ($recipient, $startsAt) {
            $changing = $recipient->liveBooking()->exists();
            $booking = $this->bookTime->asRecipient($recipient, $startsAt);
            $kind = $changing ? 'changed' : 'created';

            $this->lines->write($recipient, $kind, $booking->starts_at);
            SendBookingConfirmation::dispatch($recipient->id, $kind, $booking->starts_at->toIso8601String())->afterCommit();

            return $booking;
        });

        return $booking->refresh();
    }

    public function cancel(InvitationRecipient $recipient): Booking
    {
        $this->refuseUnlessOpen($recipient);

        return DB::transaction(function () use ($recipient) {
            $booking = $recipient->liveBooking()->first();

            if ($booking === null) {
                throw ValidationException::withMessages(['booking' => __('invitations.no_booking')]);
            }

            $booking = $this->cancelBooking->handle($booking);

            $this->lines->write($recipient, 'cancelled', $booking->starts_at);
            SendBookingConfirmation::dispatch($recipient->id, 'cancelled', $booking->starts_at->toIso8601String())->afterCommit();

            return $booking;
        });
    }

    private function refuseUnlessOpen(InvitationRecipient $recipient): void
    {
        $state = $this->state($recipient);

        if ($state !== self::OPEN) {
            throw ValidationException::withMessages([
                'booking' => __($state === self::CLOSED ? 'invitations.booking_closed' : 'invitations.deadline_passed'),
            ]);
        }
    }
}
