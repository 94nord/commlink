<?php

namespace App\Inbox\Actions;

use App\Enums\MessageDirection;
use App\Models\Message;
use App\Support\EventRecorder;
use Illuminate\Support\Str;

/**
 * An outbound message that never arrived, said where the firm will see it.
 *
 * Messages are append-only, so the failed one is not changed. Instead a line
 * is written into the conversation: by no channel (nothing carried it),
 * outbound with no author (so it is never unread and never answers anybody),
 * and quiet (the conversation does not move). `channel_data` keeps the facts
 * so the inbox can say it in the reader's language; `body` is the Danish
 * fallback.
 *
 * `message.delivery_failed` goes on the spine either way. The inbox push
 * hangs off it (BroadcastInboxUpdate), and so does anything else that cares
 * — an invitation recipient is marked Failed by a listener, so the inbox core
 * never has to know what an invitation is.
 *
 * Channel-neutral: whichever adapter or webhook learned of the failure
 * translates it into a message and a reason, and calls this.
 */
class RecordDeliveryFailure
{
    public function __construct(private readonly OpenConversation $open) {}

    /**
     * False when this failure was already recorded — a provider that reports
     * it twice, or a retried webhook — so nothing is written twice.
     */
    public function handle(Message $message, string $reason, ?string $address = null): bool
    {
        $reason = Str::limit(trim($reason) !== '' ? trim($reason) : __('inbox.delivery_failed_unknown', [], 'da'), 500);
        $address ??= $message->channel_data['to'] ?? null;

        $customer = $message->thread?->identity?->customer;
        $conversation = $customer === null ? null : $this->open->handle($customer);

        if ($conversation !== null) {
            $already = $conversation->messages()
                ->whereNull('channel')
                ->get()
                ->contains(fn (Message $line) => ($line->channel_data['source'] ?? null) === 'delivery_failure'
                    && (int) ($line->channel_data['failed_message_id'] ?? 0) === $message->id);

            if ($already) {
                return false;
            }

            $line = $conversation->messages()->create([
                'corporation_id' => $message->corporation_id,
                'channel' => null,
                'direction' => MessageDirection::Outbound,
                'user_id' => null,
                'body' => __('inbox.line_delivery_failed', [
                    'address' => (string) $address,
                    'reason' => $reason,
                ], 'da'),
                'channel_data' => [
                    'source' => 'delivery_failure',
                    'failed_message_id' => $message->id,
                    'failed_channel' => $message->channel?->value,
                    'address' => $address,
                    'reason' => $reason,
                ],
                'sent_at' => now(),
            ]);

            $conversation->showQuietly($line);
        }

        EventRecorder::record($message->corporation, 'message.delivery_failed', subject: $message, payload: [
            'address' => $address,
            'reason' => $reason,
        ]);

        return true;
    }
}
