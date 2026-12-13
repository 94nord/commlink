<?php

namespace App\Enums;

/**
 * Where one recipient's invitation stands. Booking state is not here: it is
 * read from `bookings`, never duplicated.
 */
enum InvitationRecipientStatus: string
{
    /** On a draft, or queued and not out yet. */
    case Pending = 'pending';

    case Sent = 'sent';

    /** Gave up after retrying; `failure` says why. */
    case Failed = 'failed';

    /**
     * Taken off the invitation after it went out. The row stays, so the
     * email in their conversation keeps its chip and the history its name;
     * the link stops working and a booking is cancelled.
     */
    case Removed = 'removed';
}
