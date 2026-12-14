<?php

namespace App\Jobs;

use App\Enums\AddressType;
use App\Enums\InvitationRecipientStatus;
use App\Inbox\Actions\OpenConversation;
use App\Inbox\Actions\SendOutboundMessage;
use App\Invitations\Content\DanishDates;
use App\Invitations\Content\EmailInvitationFormatter;
use App\Invitations\Content\InvitationRenderer;
use App\Models\InvitationRecipient;
use App\Support\EventRecorder;
use App\Support\FrontendUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One recipient's invitation email.
 *
 * It goes out through the inbox core like any outbound email — on a thread
 * of its own, from the firm's primary email address — so it sits in the
 * recipient's conversation and their reply threads back to it (decision 5).
 * It is sent quietly: in the timeline, but not moving the conversation or
 * putting it in Afventer (decision 6).
 *
 * A refusal (the address is gone, email was switched off) fails at once; a
 * transport error is retried, and only marked failed when the retries are
 * spent. Either way the recipient shows it — never a silent row in
 * failed_jobs.
 */
class SendInvitationToRecipient implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $recipientId) {}

    public function handle(
        InvitationRenderer $renderer,
        EmailInvitationFormatter $formatter,
        OpenConversation $open,
        SendOutboundMessage $send,
    ): void {
        $recipient = InvitationRecipient::query()
            ->with(['invitation.corporation', 'invitation.user', 'invitation.bookingSchedule.days', 'customer', 'identity'])
            ->find($this->recipientId);

        // Removed since it was queued, or already out (a retry after the
        // send went through must not send it twice).
        if ($recipient === null || in_array($recipient->status, [InvitationRecipientStatus::Sent, InvitationRecipientStatus::Removed], true)) {
            return;
        }

        try {
            $this->send($recipient, $renderer, $formatter, $open, $send);
        } catch (ValidationException $e) {
            $this->markFailed($recipient, collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (Throwable $e) {
            // Retried while there are attempts left on a real queue. Run
            // inline (the test stack, PHPUnit) there is no retry, and a
            // throw would fail the request that sent the whole invitation
            // over one recipient — so it is marked failed instead.
            if ($this->job !== null && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                throw $e;
            }

            report($e);
            $this->markFailed($recipient, __('invitations.send_failed'));
        }
    }

    public function failed(?Throwable $e): void
    {
        $recipient = InvitationRecipient::query()->with('invitation.corporation')->find($this->recipientId);

        if ($recipient !== null && ! in_array($recipient->status, [InvitationRecipientStatus::Sent, InvitationRecipientStatus::Removed], true)) {
            $this->markFailed($recipient, __('invitations.send_failed'));
        }
    }

    private function send(
        InvitationRecipient $recipient,
        InvitationRenderer $renderer,
        EmailInvitationFormatter $formatter,
        OpenConversation $open,
        SendOutboundMessage $send,
    ): void {
        $invitation = $recipient->invitation;
        $identity = $recipient->identity;

        if ($identity === null || $identity->address_type !== AddressType::Email || $recipient->customer === null) {
            throw ValidationException::withMessages(['recipient' => __('invitations.recipient_has_no_email')]);
        }

        $timezone = $invitation->bookingSchedule?->timezone ?? $invitation->corporation->timezone;

        // Minted once and kept: a retry sends the same link.
        if ($recipient->token === null) {
            $token = InvitationRecipient::newToken();
            $recipient->update([
                'token' => $token,
                'token_hash' => InvitationRecipient::hash($token),
                'token_expires_at' => $this->expiresAt($recipient, $timezone),
            ]);
        }

        $email = $formatter->format($renderer->render(
            $invitation->action,
            (string) $invitation->subject,
            (string) $invitation->body_html,
            array_filter([
                'navn' => (string) $recipient->customer->name,
                'adresse' => (string) $recipient->address,
                'deadline' => $invitation->deadline_at === null ? null : DanishDates::deadline($invitation->deadline_at, $timezone),
            ], fn ($value) => $value !== null),
            FrontendUrl::to('/b/'.$recipient->token),
        ), $invitation->corporation->email_footer_html);

        DB::transaction(function () use ($recipient, $invitation, $identity, $email, $open, $send) {
            $thread = $identity->threads()->create([
                'corporation_id' => $identity->corporation_id,
                'external_key' => (string) Str::uuid(),
                'subject' => trim($email['subject']) === '' ? null : $email['subject'],
                'corporation_address_id' => $invitation->corporation->primaryAddress(AddressType::Email)?->id,
            ]);

            $open->handle($recipient->customer);

            $message = $send->deliver($thread, $email['text'], $email['html'], $invitation->user, quiet: true);

            $recipient->update([
                'status' => InvitationRecipientStatus::Sent,
                'message_id' => $message->id,
                'sent_at' => CarbonImmutable::now(),
                'failure' => null,
            ]);

            EventRecorder::record($invitation->corporation, 'invitation.recipient_sent', subject: $recipient, payload: [
                'invitation_id' => $invitation->id,
                'message_id' => $message->id,
            ]);
        });
    }

    /**
     * 30 days after local midnight following the last visit day (decisions
     * 24 and 39).
     */
    private function expiresAt(InvitationRecipient $recipient, string $timezone): CarbonImmutable
    {
        $last = $recipient->invitation->bookingSchedule?->days->max('date');

        $from = $last === null
            ? CarbonImmutable::now($timezone)->startOfDay()
            : CarbonImmutable::parse($last->format('Y-m-d'), $timezone);

        return $from->addDay()->startOfDay()->addDays(30);
    }

    private function markFailed(InvitationRecipient $recipient, string $reason): void
    {
        $recipient->update([
            'status' => InvitationRecipientStatus::Failed,
            'failure' => Str::limit($reason, 250),
        ]);

        EventRecorder::record($recipient->invitation->corporation, 'invitation.recipient_failed', subject: $recipient, payload: [
            'invitation_id' => $recipient->invitation_id,
            'failure' => $reason,
        ]);
    }
}
