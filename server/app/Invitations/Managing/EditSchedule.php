<?php

namespace App\Invitations\Managing;

use App\Enums\InvitationStatus;
use App\Invitations\Booking\Availability;
use App\Invitations\Booking\OutsideWindow;
use App\Invitations\Booking\ScheduleRules;
use App\Invitations\Booking\ScheduleWriter;
use App\Invitations\Content\InvitationRenderer;
use App\Models\Booking;
use App\Models\Invitation;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Tidsplan tab (slice 6 of docs/invitations-plan.md): a sent
 * invitation's rules and deadline, edited at any time (decision 15). Free
 * times adapt at once, since they are computed; bookings never move. One
 * that the new rules leave outside the window stays, and the page warns
 * about it until it is moved or the rules cover it again.
 *
 * preview() says what a change would do before it is saved: "Giver 6 færre
 * tider · 2 bookinger ligger uden for tidsrummet". Free times are counted
 * as the page's header counts them, from now plus the notice.
 */
class EditSchedule
{
    public function __construct(
        private readonly ScheduleWriter $writer,
        private readonly Availability $availability,
        private readonly OutsideWindow $outsideWindow,
        private readonly InvitationRenderer $renderer,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated by InvitationScheduleRequest
     * @return array{free_before: int, free_after: int, outside: list<array<string, mixed>>}
     */
    public function preview(Invitation $invitation, array $data): array
    {
        $this->refuseUnlessSent($invitation);

        $schedule = $invitation->bookingSchedule;
        $rules = ScheduleRules::fromArray($data['schedule'], $schedule->timezone);
        $now = CarbonImmutable::now();

        return [
            'free_before' => $this->availability->for($schedule, $now->addHours($schedule->notice_hours))->count(),
            'free_after' => $this->availability->forRules($rules, $now->addHours((int) $data['schedule']['notice_hours']))->count(),
            'outside' => $this->outside($invitation, $rules),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated by InvitationScheduleRequest
     */
    public function handle(Invitation $invitation, array $data, User $user): Invitation
    {
        $this->refuseUnlessSent($invitation);

        $deadline = filled($data['deadline'] ?? null)
            ? CarbonImmutable::parse($data['deadline'], $invitation->bookingSchedule->timezone)
            : null;

        // Recipients added later get the content as it stands; a {deadline}
        // in it with no deadline to fill it would go out blank.
        if ($deadline === null && in_array('deadline', $this->renderer->used($invitation->subject.' '.$invitation->body_html), true)) {
            throw ValidationException::withMessages(['deadline' => __('invitations.deadline_placeholder_without_deadline')]);
        }

        return DB::transaction(function () use ($invitation, $data, $user, $deadline) {
            $this->writer->write($invitation, $invitation->bookingSchedule, $data['schedule']);
            $invitation->update(['deadline_at' => $deadline]);
            $invitation->unsetRelation('bookingSchedule');

            // A link opens until 30 days after the last visit day (decision
            // 24), so moving the last day moves that too.
            $end = InvitationClosing::lastDayEnd($invitation);
            if ($end !== null) {
                $invitation->recipients()->whereNotNull('token_hash')->update(['token_expires_at' => $end->addDays(30)->utc()]);
            }

            EventRecorder::record($invitation->corporation, 'invitation.schedule_changed', subject: $invitation, actor: $user, payload: [
                'outside' => count($this->outside($invitation)),
            ]);

            return $invitation->fresh();
        });
    }

    /**
     * Upcoming bookings on this invitation the rules leave outside the
     * window — the saved rules, unless others are given.
     *
     * @return list<array<string, mixed>>
     */
    public function outside(Invitation $invitation, ?ScheduleRules $rules = null): array
    {
        $schedule = $invitation->bookingSchedule;

        if ($schedule === null || $invitation->status === InvitationStatus::Draft) {
            return [];
        }

        $rules ??= $schedule->rules();
        $bookings = $schedule->bookings()
            ->live()
            ->where('ends_at', '>', CarbonImmutable::now()->utc())
            ->with(['recipient.customer', 'staff:id,name'])
            ->orderBy('starts_at')
            ->get();

        return array_map(fn (Booking $booking) => [
            'id' => $booking->id,
            'name' => $booking->recipient->customer?->name ?? $booking->recipient->name,
            'starts_at' => $booking->starts_at->setTimezone($schedule->timezone)->toIso8601String(),
            'date' => $booking->starts_at->setTimezone($schedule->timezone)->format('Y-m-d'),
            'staff' => $booking->staff?->name,
        ], $this->outsideWindow->filter($rules, $bookings));
    }

    private function refuseUnlessSent(Invitation $invitation): void
    {
        if ($invitation->status === InvitationStatus::Draft || $invitation->bookingSchedule === null) {
            throw ValidationException::withMessages(['invitation' => __('invitations.not_sent')]);
        }
    }
}
