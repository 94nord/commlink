<?php

namespace App\Invitations\Actions;

/**
 * The recipient books a time (docs/invitations-plan.md). The engine itself is
 * App\Invitations\Booking; this is the action's face to the invitation layer.
 */
class BookingAction implements InvitationAction
{
    public const KEY = 'booking';

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * None yet. `{booket_tid}` belongs in the confirmation, not in the
     * invitation — nothing is booked when it goes out — and confirmations are
     * fixed text in the first version (docs/invitations-plan.md, decision 25).
     */
    public function placeholders(): array
    {
        return [];
    }

    public function linkLabel(): string
    {
        return 'Book en tid';
    }
}
