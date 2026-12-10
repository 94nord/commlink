<?php

namespace App\Invitations\Actions;

/**
 * What an invitation's link asks the recipient to do. Booking a time is the
 * first; photo upload, approving extra work or answering a question could
 * follow. A new action is one class registered in InvitationActionRegistry —
 * the invitation layer itself does not change.
 */
interface InvitationAction
{
    /**
     * The stable key stored on `invitations.action`.
     */
    public function key(): string;

    /**
     * Placeholders this action adds to the shared ones, e.g. `booket_tid`.
     *
     * @return list<string>
     */
    public function placeholders(): array;

    /**
     * What the link says where a channel shows it as a button, e.g.
     * "Book en tid". Danish: the recipient-facing text is Danish throughout.
     */
    public function linkLabel(): string;
}
