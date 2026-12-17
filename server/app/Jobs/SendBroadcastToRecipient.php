<?php

namespace App\Jobs;

use App\Broadcasts\BroadcastRenderer;
use App\Enums\AddressType;
use App\Enums\BroadcastRecipientStatus;
use App\Inbox\Actions\OpenConversation;
use App\Inbox\Actions\SendOutboundMessage;
use App\Inbox\Support\HtmlSanitizer;
use App\Models\BroadcastRecipient;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One recipient's email from an udsendelse (docs/cases-plan.md, decisions
 * 19 and 20).
 *
 * Through the inbox core like any outbound email, on a new thread of its
 * own from the firm's primary address — never BCC — so it sits in the
 * person's conversation and their reply threads back to it. Sent quietly:
 * in the timeline, but not moving the conversation, not into Afventer, not
 * out of the archive. Linked to its sag when the udsendelse went to sager.
 *
 * A refusal fails at once; a transport error is retried, and only marked
 * failed when the retries are spent.
 */
class SendBroadcastToRecipient implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $recipientId) {}

    public function handle(BroadcastRenderer $renderer, HtmlSanitizer $sanitizer, OpenConversation $open, SendOutboundMessage $send): void
    {
        $recipient = BroadcastRecipient::query()
            ->with(['broadcast.corporation', 'broadcast.user', 'customer', 'caseFile', 'identity'])
            ->find($this->recipientId);

        // Already out: a retry after the send went through must not send twice.
        if ($recipient === null || $recipient->status !== BroadcastRecipientStatus::Pending) {
            return;
        }

        try {
            $this->send($recipient, $renderer, $sanitizer, $open, $send);
        } catch (ValidationException $e) {
            $this->markFailed($recipient, collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (Throwable $e) {
            // Retried on a real queue while attempts are left. Run inline
            // (the test stack, PHPUnit) a throw would fail the request that
            // sent the whole udsendelse over one recipient.
            if ($this->job !== null && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                throw $e;
            }

            report($e);
            $this->markFailed($recipient, __('broadcasts.send_failed'));
        }
    }

    public function failed(?Throwable $e): void
    {
        $recipient = BroadcastRecipient::query()->with('broadcast.corporation')->find($this->recipientId);

        if ($recipient !== null && $recipient->status === BroadcastRecipientStatus::Pending) {
            $this->markFailed($recipient, __('broadcasts.send_failed'));
        }
    }

    private function send(BroadcastRecipient $recipient, BroadcastRenderer $renderer, HtmlSanitizer $sanitizer, OpenConversation $open, SendOutboundMessage $send): void
    {
        $broadcast = $recipient->broadcast;
        $identity = $recipient->identity;

        if ($identity === null || $identity->address_type !== AddressType::Email || $recipient->customer === null || $recipient->customer->trashed()) {
            throw ValidationException::withMessages(['recipient' => __('broadcasts.recipient_has_no_email')]);
        }

        $email = $renderer->render($broadcast->audience, $broadcast->subject, (string) $broadcast->body_html, $recipient);
        $html = $sanitizer->sanitize($email['html']);
        $footer = $broadcast->corporation->email_footer_html;
        $footer = $footer === null || trim($footer) === '' ? null : $sanitizer->sanitize($footer);

        DB::transaction(function () use ($recipient, $broadcast, $identity, $email, $html, $footer, $sanitizer, $open, $send) {
            $thread = $identity->threads()->create([
                'corporation_id' => $identity->corporation_id,
                'external_key' => (string) Str::uuid(),
                'subject' => trim($email['subject']) === '' ? null : $email['subject'],
                'corporation_address_id' => $broadcast->corporation->primaryAddress(AddressType::Email)?->id,
            ]);

            $open->handle($recipient->customer);

            $message = $send->deliver(
                $thread,
                $sanitizer->toPlainText($html),
                $html,
                $broadcast->user,
                quiet: true,
                footerHtml: $footer,
                caseFile: $recipient->caseFile,
            );

            $recipient->update([
                'status' => BroadcastRecipientStatus::Sent,
                'message_id' => $message->id,
                'sent_at' => CarbonImmutable::now(),
                'failure' => null,
            ]);

            EventRecorder::record($broadcast->corporation, 'broadcast.recipient_sent', subject: $recipient, payload: [
                'broadcast_id' => $broadcast->id,
                'message_id' => $message->id,
            ]);
        });
    }

    private function markFailed(BroadcastRecipient $recipient, string $reason): void
    {
        $recipient->update([
            'status' => BroadcastRecipientStatus::Failed,
            'failure' => Str::limit($reason, 250),
        ]);

        EventRecorder::record($recipient->broadcast->corporation, 'broadcast.recipient_failed', subject: $recipient, payload: [
            'broadcast_id' => $recipient->broadcast_id,
            'failure' => $reason,
        ]);
    }
}
