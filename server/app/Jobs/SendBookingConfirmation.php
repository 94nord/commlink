<?php

namespace App\Jobs;

use App\Inbox\Actions\SendOutboundMessage;
use App\Invitations\Content\DanishDates;
use App\Invitations\Content\EmailInvitationFormatter;
use App\Invitations\Content\RenderedInvitation;
use App\Models\InvitationRecipient;
use App\Support\FrontendUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The fixed Danish confirmation (decision 25) after a recipient books,
 * changes or cancels: the time, the address, the link, the firm's name. It
 * goes on the invitation's own email thread, so it reads as part of the same
 * exchange, and quietly, like the invitation itself.
 *
 * The booking is already made when this runs; a confirmation that cannot be
 * sent does not undo it.
 */
class SendBookingConfirmation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /**
     * @param  'created'|'changed'|'cancelled'  $kind
     */
    public function __construct(
        public readonly int $recipientId,
        public readonly string $kind,
        public readonly string $startsAt,
    ) {}

    public function handle(EmailInvitationFormatter $formatter, SendOutboundMessage $send): void
    {
        $recipient = InvitationRecipient::query()
            ->with(['invitation.corporation', 'invitation.bookingSchedule', 'customer', 'message.thread'])
            ->find($this->recipientId);

        $thread = $recipient?->message?->thread;

        // No invitation email to answer under, or nobody to address it to.
        if ($thread === null || $recipient->customer === null || $recipient->token === null) {
            return;
        }

        $invitation = $recipient->invitation;
        $time = DanishDates::visit(CarbonImmutable::parse($this->startsAt), $invitation->bookingSchedule->timezone);

        $paragraphs = [
            __('invitations.confirmation_greeting', ['name' => $recipient->customer->name], 'da'),
            __('invitations.confirmation_'.$this->kind, ['time' => $time], 'da'),
            __('invitations.confirmation_address', ['address' => (string) $recipient->address], 'da'),
        ];

        $body = collect($paragraphs)->map(fn (string $text) => '<p>'.e($text).'</p>')->implode('')
            .'<p>{link}</p>'
            .'<p>'.e(__('invitations.confirmation_signoff', [], 'da')).'<br>'.e($invitation->corporation->name).'</p>';

        $email = $formatter->format(new RenderedInvitation(
            subject: (string) $thread->subject,
            bodyHtml: $body,
            link: FrontendUrl::to('/b/'.$recipient->token),
            linkLabel: __($this->kind === 'cancelled' ? 'invitations.confirmation_rebook_link' : 'invitations.confirmation_change_link', [], 'da'),
        ), $invitation->corporation->email_footer_html);

        try {
            $send->deliver($thread, $email['text'], $email['html'], null, quiet: true);
        } catch (Throwable $e) {
            // Retried on a real queue; inline, the request that booked must
            // not fail over its confirmation — the booking stands.
            if ($this->job !== null && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                throw $e;
            }

            report($e);
        }
    }
}
