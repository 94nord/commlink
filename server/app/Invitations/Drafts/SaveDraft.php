<?php

namespace App\Invitations\Drafts;

use App\Enums\InvitationStatus;
use App\Inbox\Support\HtmlSanitizer;
use App\Invitations\Actions\BookingAction;
use App\Models\BookingSchedule;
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

            $schedule = $this->saveSchedule($invitation, $schedule, $data['schedule']);
            $this->saveRecipients($corporation, $invitation, $data['recipients']);

            EventRecorder::record($corporation, $creating ? 'invitation.created' : 'invitation.updated', subject: $invitation, actor: $user);

            return $invitation->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveSchedule(Invitation $invitation, ?BookingSchedule $schedule, array $data): BookingSchedule
    {
        $attributes = [
            'visit_minutes' => $data['visit_minutes'],
            'gap_minutes' => $data['gap_minutes'],
            'rounding_minutes' => $data['rounding_minutes'],
            'notice_hours' => $data['notice_hours'],
        ];

        $schedule = $schedule !== null
            ? tap($schedule)->update($attributes)
            : $invitation->bookingSchedule()->create($attributes);

        $schedule->staff()->sync(collect($data['staff_ids'])
            ->values()
            ->mapWithKeys(fn ($staffId, $position) => [(int) $staffId => ['position' => $position]])
            ->all());

        $schedule->days()->delete();
        foreach ($data['days'] as $day) {
            $schedule->days()->create([
                'staff_id' => $day['staff_id'] ?? null,
                'date' => $day['date'],
                'starts_at' => $day['starts_at'],
                'ends_at' => $day['ends_at'],
            ]);
        }

        $schedule->breaks()->delete();
        foreach ($data['breaks'] as $break) {
            $schedule->breaks()->create([
                'staff_id' => $break['staff_id'] ?? null,
                'date' => $break['date'] ?? null,
                'starts_at' => $break['starts_at'],
                'ends_at' => $break['ends_at'],
            ]);
        }

        return $schedule;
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
