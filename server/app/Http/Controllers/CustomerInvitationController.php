<?php

namespace App\Http\Controllers;

use App\Enums\InvitationStatus;
use App\Models\InvitationRecipient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "Invitationer" card on a customer's page (slice 7 of
 * docs/invitations-plan.md): every invitation the person has been sent,
 * and where their booking stands on it. One entry per recipient row, since
 * one person can be on one invitation at two addresses.
 *
 * Its own endpoint behind `module:invitations` rather than part of the
 * customer, so the customer API knows nothing of invitations.
 */
class CustomerInvitationController extends Controller
{
    public function index(Request $request, int $customer): JsonResponse
    {
        $customer = $request->user()->corporation->customers()->findOrFail($customer);

        $recipients = InvitationRecipient::query()
            ->where('customer_id', $customer->id)
            ->whereHas('invitation', fn ($query) => $query->where('status', '!=', InvitationStatus::Draft))
            ->with(['invitation.bookingSchedule:id,invitation_id,timezone', 'liveBooking.staff:id,name'])
            ->withExists(['bookings as has_cancelled' => fn ($query) => $query->whereNotNull('cancelled_at')])
            ->get()
            ->sortByDesc(fn (InvitationRecipient $recipient) => $recipient->invitation->sent_at?->getTimestamp() ?? 0)
            ->values();

        return response()->json([
            'invitations' => $recipients->map(function (InvitationRecipient $recipient) {
                $invitation = $recipient->invitation;
                $timezone = $invitation->bookingSchedule?->timezone ?? $invitation->corporation->timezone;
                $booking = $recipient->liveBooking;

                return [
                    'id' => $invitation->id,
                    'title' => $invitation->title,
                    'status' => $invitation->status,
                    'timezone' => $timezone,
                    'recipient_id' => $recipient->id,
                    'address' => $recipient->address,
                    'recipient_status' => $recipient->status,
                    'booking_state' => $recipient->bookingState(),
                    'booking' => $booking === null ? null : [
                        'starts_at' => $booking->starts_at->setTimezone($timezone)->toIso8601String(),
                        'ends_at' => $booking->ends_at->setTimezone($timezone)->toIso8601String(),
                        'staff' => $booking->staff?->name,
                    ],
                ];
            }),
        ]);
    }
}
