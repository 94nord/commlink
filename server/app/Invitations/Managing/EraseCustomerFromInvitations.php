<?php

namespace App\Invitations\Managing;

use App\Invitations\Booking\CancelBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\InvitationRecipient;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What erasing a customer does to their invitations (decision 32): upcoming
 * bookings are cancelled, freeing the times; past ones stay, without a name.
 * The recipient rows lose everything that was about the person — the visit
 * address, the name and email a new row was made from, the link.
 *
 * Runs whether or not the firm still has invitations switched on: personal
 * data is erased regardless. Nobody is told — there is nobody left to tell.
 */
class EraseCustomerFromInvitations
{
    public function __construct(private readonly CancelBooking $cancelBooking) {}

    public function handle(Customer $customer, User $user): void
    {
        $recipients = InvitationRecipient::query()->where('customer_id', $customer->id)->get();

        if ($recipients->isEmpty()) {
            return;
        }

        Booking::query()
            ->whereIn('invitation_recipient_id', $recipients->pluck('id'))
            ->whereNull('cancelled_at')
            ->where('starts_at', '>', CarbonImmutable::now())
            ->get()
            ->each(fn (Booking $booking) => $this->cancelBooking->handle($booking, $user));

        InvitationRecipient::query()->whereKey($recipients->pluck('id'))->update([
            'customer_id' => null,
            'identity_id' => null,
            'name' => null,
            'email' => null,
            'address' => null,
            'token_hash' => null,
            'token' => null,
            'token_expires_at' => null,
        ]);
    }
}
