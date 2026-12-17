<?php

namespace App\Listeners;

use App\Enums\BroadcastRecipientStatus;
use App\Enums\MessageDirection;
use App\Events\DomainEventRecorded;
use App\Models\BroadcastRecipient;
use App\Models\Message;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What became of an udsendelse's email, read off the spine
 * (docs/cases-plan.md, slice 5) so the inbox core stays ignorant of
 * udsendelser:
 *
 * - a reply in the recipient's thread marks them replied (an
 *   out-of-office does not count — nobody wrote it);
 * - a bounce marks them failed with the provider's reason, as
 *   FailBouncedInvitationRecipient does for invitations.
 */
class TrackBroadcastRecipient
{
    public function handle(DomainEventRecorded $event): void
    {
        $message = $event->event->subject;

        if (! $message instanceof Message) {
            return;
        }

        match ($event->event->type) {
            'message.received' => $this->replied($message),
            'message.delivery_failed' => $this->bounced($message, (string) ($event->event->payload['reason'] ?? __('broadcasts.send_failed'))),
            default => null,
        };
    }

    private function replied(Message $message): void
    {
        if ($message->direction !== MessageDirection::Inbound || $message->automatic || $message->thread_id === null) {
            return;
        }

        $recipient = BroadcastRecipient::query()
            ->with('broadcast.corporation')
            ->where('status', BroadcastRecipientStatus::Sent)
            ->whereNull('replied_at')
            ->whereHas('message', fn ($query) => $query->where('thread_id', $message->thread_id))
            ->first();

        if ($recipient === null) {
            return;
        }

        $recipient->update(['replied_at' => CarbonImmutable::now()]);

        EventRecorder::record($recipient->broadcast->corporation, 'broadcast.recipient_replied', subject: $recipient, payload: [
            'broadcast_id' => $recipient->broadcast_id,
            'message_id' => $message->id,
        ]);
    }

    private function bounced(Message $message, string $reason): void
    {
        $recipient = BroadcastRecipient::query()
            ->with('broadcast.corporation')
            ->where('message_id', $message->getKey())
            ->where('status', BroadcastRecipientStatus::Sent)
            ->first();

        if ($recipient === null) {
            return;
        }

        $recipient->update([
            'status' => BroadcastRecipientStatus::Failed,
            'failure' => Str::limit($reason, 250),
        ]);

        EventRecorder::record($recipient->broadcast->corporation, 'broadcast.recipient_failed', subject: $recipient, payload: [
            'broadcast_id' => $recipient->broadcast_id,
            'failure' => $reason,
            'bounced' => true,
        ]);
    }
}
