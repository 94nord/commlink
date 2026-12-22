<?php

namespace App\Broadcasts;

use App\Enums\AddressType;
use App\Enums\BroadcastRecipientStatus;
use App\Enums\ChannelStatus;
use App\Inbox\ChannelAvailability;
use App\Jobs\SendBroadcastToRecipient;
use App\Models\Broadcast;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sends an udsendelse (docs/cases-plan.md, decision 19).
 *
 * Everything that would make the emails wrong or impossible is refused
 * before anything changes. Then the broadcast is marked sent and each
 * recipient queued as a job of its own once that has committed, so one bad
 * address cannot hold up the rest.
 */
class SendBroadcast
{
    public function __construct(
        private readonly ChannelAvailability $availability,
        private readonly BroadcastRenderer $renderer,
    ) {}

    public function handle(Broadcast $broadcast, User $user): Broadcast
    {
        $sent = DB::transaction(function () use ($broadcast, $user): Broadcast {
            // Locked, so a double click sends once: the second waits here,
            // then finds it sent and is refused.
            $broadcast = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
            $broadcast->load(['corporation', 'recipients']);

            $this->refuseUnsendable($broadcast);

            $broadcast->update(['sent_at' => CarbonImmutable::now()]);

            EventRecorder::record($broadcast->corporation, 'broadcast.sent', subject: $broadcast, actor: $user, payload: [
                'recipients' => $broadcast->recipients->where('status', BroadcastRecipientStatus::Pending)->count(),
                'skipped' => $broadcast->recipients->where('status', BroadcastRecipientStatus::Skipped)->count(),
            ]);

            return $broadcast;
        });

        foreach ($sent->recipients->where('status', BroadcastRecipientStatus::Pending) as $recipient) {
            SendBroadcastToRecipient::dispatch($recipient->id)->afterCommit();
        }

        return $sent;
    }

    private function refuseUnsendable(Broadcast $broadcast): void
    {
        if ($broadcast->isSent()) {
            throw ValidationException::withMessages(['broadcast' => __('broadcasts.already_sent')]);
        }

        // Email only, like everything that sends in bulk (decision 21).
        if ($this->availability->forCorporation($broadcast->corporation, AddressType::Email) !== ChannelStatus::Active) {
            throw ValidationException::withMessages(['broadcast' => __('broadcasts.email_not_available')]);
        }

        $errors = [];

        if ($broadcast->recipients->where('status', BroadcastRecipientStatus::Pending)->isEmpty()) {
            $errors['recipients'][] = __('broadcasts.no_recipients');
        }

        if (trim($broadcast->subject) === '') {
            $errors['subject'][] = __('broadcasts.subject_required');
        }

        if (trim(strip_tags((string) $broadcast->body_html)) === '') {
            $errors['body_html'][] = __('broadcasts.body_required');
        }

        // A placeholder nothing can fill would reach every recipient as
        // literal braces.
        $text = $broadcast->subject.' '.$broadcast->body_html;
        $unknown = $this->renderer->unknown($text, $broadcast->recipients);
        if ($unknown !== []) {
            $errors['body_html'][] = __('broadcasts.unknown_placeholders', [
                'placeholders' => implode(', ', array_map(fn ($p) => '{'.$p.'}', $unknown)),
            ]);
        }

        // …and one with nothing to fill it from would reach the people who
        // are about no sag as a gap in the sentence.
        $needsFallback = $this->renderer->needsFallback($text, $broadcast->recipients);
        if ($needsFallback !== []) {
            $errors['body_html'][] = __('broadcasts.needs_fallback', [
                'placeholders' => implode(', ', array_map(fn ($p) => '{'.$p.'}', $needsFallback)),
                'example' => '{'.$needsFallback[0].'|…}',
            ]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
