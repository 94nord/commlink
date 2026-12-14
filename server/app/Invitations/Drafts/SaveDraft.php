<?php

namespace App\Invitations\Drafts;

use App\Enums\InvitationStatus;
use App\Inbox\Support\HtmlSanitizer;
use App\Invitations\Actions\BookingAction;
use App\Invitations\Booking\ScheduleWriter;
use App\Models\Corporation;
use App\Models\Invitation;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create or overwrite a draft from the whole form, validated by
 * InvitationDraftRequest.
 *
 * A draft is saved whole every time: its schedule rows and recipient rows
 * are replaced, not patched. That is safe only because a draft has no
 * bookings and no links yet — which is why only a draft can be saved here.
 */
class SaveDraft
{
    public function __construct(
        private readonly RecipientRows $recipientRows,
        private readonly HtmlSanitizer $sanitizer,
        private readonly ScheduleWriter $scheduleWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Corporation $corporation, ?Invitation $invitation, array $data, User $user): Invitation
    {
        if ($invitation !== null && $invitation->status !== InvitationStatus::Draft) {
            throw ValidationException::withMessages(['status' => __('invitations.not_a_draft')]);
        }

        return DB::transaction(function () use ($corporation, $invitation, $data, $user) {
            $creating = $invitation === null;
            $invitation ??= new Invitation([
                'corporation_id' => $corporation->id,
                'user_id' => $user->id,
                'status' => InvitationStatus::Draft,
                'action' => $data['action'] ?? BookingAction::KEY,
            ]);

            $schedule = $invitation->bookingSchedule;
            $timezone = $schedule?->timezone ?? $corporation->timezone;

            $invitation->fill([
                'title' => $data['title'],
                'subject' => $data['subject'] ?? null,
                'body_html' => filled($data['body_html'] ?? null) ? $this->sanitizer->sanitize($data['body_html']) : null,
                'deadline_at' => filled($data['deadline'] ?? null) ? CarbonImmutable::parse($data['deadline'], $timezone) : null,
            ])->save();

            $this->scheduleWriter->write($invitation, $schedule, $data['schedule']);
            $this->saveRecipients($corporation, $invitation, $data['recipients']);

            EventRecorder::record($corporation, $creating ? 'invitation.created' : 'invitation.updated', subject: $invitation, actor: $user);

            return $invitation->fresh();
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveRecipients(Corporation $corporation, Invitation $invitation, array $rows): void
    {
        $invitation->recipients()->delete();

        foreach ($this->recipientRows->resolve($corporation, $rows) as $resolved) {
            // The request has already refused invalid rows; duplicates are
            // left out quietly, as the form shows them.
            if (! in_array($resolved['status'], ['customer', 'existing', 'new'], true)) {
                continue;
            }

            $invitation->recipients()->create($resolved['row'] + ['corporation_id' => $corporation->id]);
        }
    }
}
