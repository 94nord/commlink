<?php

namespace App\Listeners;

use App\Enums\InvitationRecipientStatus;
use App\Events\DomainEventRecorded;
use App\Models\InvitationRecipient;
use App\Models\Message;
use App\Support\EventRecorder;
use Illuminate\Support\Str;

/**
 * An invitation that bounced is an invitation the recipient never got: the
 * recipient goes to Failed with the provider's reason, where the invitation
 * page already shows it (docs/product.md → "First customer and launch
 * scope").
 *
 * On the spine rather than inside RecordDeliveryFailure, so the inbox core
 * stays ignorant of invitations. Only a recipient still marked Sent moves: a
 * removed one stays removed, and a failed one already says why.
 */
class FailBouncedInvitationRecipient
{
    public function handle(DomainEventRecorded $event): void
    {
        if ($event->event->type !== 'message.delivery_failed' || ! $event->event->subject instanceof Message) {
            return;
        }

        $recipient = InvitationRecipient::query()
            ->with('invitation.corporation')
            ->where('message_id', $event->event->subject->getKey())
            ->where('status', InvitationRecipientStatus::Sent)
            ->first();

        if ($recipient === null) {
            return;
        }

        $reason = (string) ($event->event->payload['reason'] ?? __('invitations.send_failed'));

        $recipient->update([
            'status' => InvitationRecipientStatus::Failed,
            'failure' => Str::limit($reason, 250),
        ]);

        EventRecorder::record($recipient->invitation->corporation, 'invitation.recipient_failed', subject: $recipient, payload: [
            'invitation_id' => $recipient->invitation_id,
            'failure' => $reason,
            'bounced' => true,
        ]);
    }
}
