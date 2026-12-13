<?php

namespace App\Invitations\Booking;

use App\Enums\MessageDirection;
use App\Inbox\Actions\OpenConversation;
use App\Invitations\Content\DanishDates;
use App\Models\InvitationRecipient;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What happened to a recipient's booking, as a line in their conversation
 * (docs/invitations-plan.md, "The inbox"): by no channel, since nothing
 * carried it (the upload link's mechanism), and as outbound so it is never
 * counted unread. Quiet: it never moves the conversation or starts an
 * Afventer clock.
 *
 * `channel_data` keeps the facts, so the inbox can say it in the reader's
 * language; `body` is the Danish fallback. `actor` is the user who did it,
 * or null when the recipient did it themselves.
 */
class BookingLines
{
    public function __construct(private readonly OpenConversation $open) {}

    public function write(InvitationRecipient $recipient, string $kind, ?CarbonImmutable $startsAt, ?User $actor = null): void
    {
        // An erased customer has no conversation to write in.
        if ($recipient->customer === null) {
            return;
        }

        $invitation = $recipient->invitation;
        $timezone = $invitation->bookingSchedule->timezone;
        $conversation = $this->open->handle($recipient->customer);

        $message = $conversation->messages()->create([
            'corporation_id' => $invitation->corporation_id,
            'channel' => null,
            'direction' => MessageDirection::Outbound,
            'user_id' => $actor?->id,
            'body' => __('invitations.line_'.$kind, [
                'name' => $recipient->customer->name,
                'time' => $startsAt === null ? '' : DanishDates::visit($startsAt, $timezone),
                'actor' => $actor?->name,
                'title' => $invitation->title,
            ], 'da'),
            'channel_data' => [
                'source' => 'invitation_booking',
                'kind' => $kind,
                'invitation_id' => $invitation->id,
                'invitation_title' => $invitation->title,
                'starts_at' => $startsAt?->toIso8601String(),
                'timezone' => $timezone,
                'address' => $recipient->address,
                'actor' => $actor?->name,
            ],
            'sent_at' => now(),
        ]);

        $conversation->showQuietly($message);
    }
}
