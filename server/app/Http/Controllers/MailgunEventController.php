<?php

namespace App\Http\Controllers;

use App\Enums\Channel;
use App\Enums\MessageDirection;
use App\Inbox\Actions\RecordDeliveryFailure;
use App\Models\EmailMessageId;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mailgun's delivery events, already signature-checked
 * (VerifyMailgunSignature reads the signature nested in the JSON body).
 *
 * Only the failures that are final matter here: `failed` with severity
 * `permanent` — a hard bounce, or Mailgun refusing to try an address already
 * on its bounce list — and `rejected`. A temporary failure is Mailgun's to
 * retry, and a delivery is not news. Everything else is acknowledged and
 * ignored, so subscribing to more events than this reads does no harm.
 *
 * The message is found by the Message-ID we minted and sent with it, which
 * Mailgun reports back without brackets. The only file that knows these
 * field names; what it hands on is a message and a reason.
 *
 * Answers 200 to everything it understood, matched or not — a message we do
 * not hold will not appear by trying again. A throw is a 500, and Mailgun
 * retries.
 */
class MailgunEventController extends Controller
{
    public function __invoke(Request $request, string $token, RecordDeliveryFailure $record): Response
    {
        $expected = (string) config('inbox.email.webhook_token');

        abort_if($expected === '' || ! hash_equals($expected, $token), 404);

        $data = $request->input('event-data');

        if (! is_array($data)) {
            return response('', 406);
        }

        $event = (string) ($data['event'] ?? '');
        $final = ($event === 'failed' && ($data['severity'] ?? null) === 'permanent') || $event === 'rejected';

        if (! $final) {
            return response()->noContent();
        }

        $messageId = trim((string) data_get($data, 'message.headers.message-id', ''), " \t\n\r\0\x0B<>");
        $message = $messageId === '' ? null : $this->outbound($messageId);

        if ($message === null) {
            Log::info('Mailgun delivery failure for a message we do not hold', [
                'event' => $event,
                'message_id' => $messageId,
            ]);

            return response()->noContent();
        }

        $record->handle($message, $this->reason($data), $data['recipient'] ?? null);

        return response()->noContent();
    }

    /**
     * Our outbound email carrying this id. The id table narrows it to one
     * thread; the id itself is in that message's channel_data.
     */
    private function outbound(string $messageId): ?Message
    {
        $threadId = EmailMessageId::query()->where('message_id', $messageId)->value('thread_id');

        if ($threadId === null) {
            return null;
        }

        return Message::query()
            ->where('thread_id', $threadId)
            ->where('channel', Channel::Email)
            ->where('direction', MessageDirection::Outbound)
            ->get()
            ->first(fn (Message $message) => ($message->channel_data['message_id'] ?? null) === $messageId);
    }

    /**
     * The most human thing Mailgun said about it. The receiving server's own
     * words come first — "the account does not exist" says more than any
     * category — then Mailgun's.
     *
     * @param  array<string, mixed>  $data
     */
    private function reason(array $data): string
    {
        $candidates = [
            data_get($data, 'delivery-status.description'),
            data_get($data, 'delivery-status.message'),
            data_get($data, 'reject.description'),
            data_get($data, 'reject.reason'),
            $data['reason'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }
}
