<?php

namespace App\Invitations\Booking;

use App\Models\Booking;
use App\Models\BookingSchedule;
use App\Models\InvitationRecipient;
use App\Models\Staff;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Book a recipient's time, or move the one they have.
 *
 * Every write locks the schedule's staff rows first, so two bookings that
 * could land on the same person are serialized, and then decides against a
 * fresh computation inside the lock. On PostgreSQL an exclusion constraint
 * on bookings backs this up.
 *
 * A recipient picks a start from the pooled free times and is bound by the
 * notice; the least-booked free staff member is assigned (tie: list order).
 * An admin may book any start and length, for a chosen staff member or the
 * least-booked free one, and is never bound by the notice — the only thing
 * an admin cannot do is put one person in two places at once.
 */
class BookTime
{
    public function __construct(private readonly Availability $availability) {}

    public function asRecipient(InvitationRecipient $recipient, CarbonImmutable $startsAt): Booking
    {
        // Query bindings are not covered by StoresDatesInUtc: the overlap
        // and availability queries compare in UTC, so the input is UTC too.
        $startsAt = $startsAt->utc();

        return DB::transaction(function () use ($recipient, $startsAt) {
            $schedule = $this->lock($recipient);
            $current = $recipient->liveBooking()->first();
            $notBefore = CarbonImmutable::now()->addHours($schedule->notice_hours);

            if ($current !== null && $current->starts_at->lt($notBefore)) {
                throw ValidationException::withMessages(['starts_at' => __('invitations.within_notice')]);
            }

            $free = $this->availability->for($schedule, $notBefore, $current?->id);
            $candidates = $free->staffAt($startsAt);

            if ($candidates === []) {
                throw ValidationException::withMessages(['starts_at' => __('invitations.time_unavailable')]);
            }

            return $this->write(
                $schedule,
                $recipient,
                $current,
                $this->leastBooked($schedule, $candidates, $current?->id),
                $startsAt,
                $startsAt->addMinutes($schedule->visit_minutes),
                null,
            );
        });
    }

    public function asAdmin(
        InvitationRecipient $recipient,
        CarbonImmutable $startsAt,
        User $user,
        ?int $minutes = null,
        ?Staff $staff = null,
    ): Booking {
        $startsAt = $startsAt->utc();

        return DB::transaction(function () use ($recipient, $startsAt, $user, $minutes, $staff) {
            $schedule = $this->lock($recipient);
            $current = $recipient->liveBooking()->first();
            $endsAt = $startsAt->addMinutes($minutes ?? $schedule->visit_minutes);
            $staffIds = $schedule->staff->pluck('id')->all();

            if ($staff !== null && ! in_array($staff->id, $staffIds, true)) {
                throw ValidationException::withMessages(['staff_id' => __('invitations.staff_not_bookable')]);
            }

            $candidates = array_values(array_filter(
                $staff !== null ? [$staff->id] : $staffIds,
                fn (int $staffId) => ! $this->overlaps($staffId, $startsAt, $endsAt, $current?->id),
            ));

            if ($candidates === []) {
                throw ValidationException::withMessages([
                    $staff !== null ? 'staff_id' : 'starts_at' => __($staff !== null ? 'invitations.staff_busy' : 'invitations.time_unavailable'),
                ]);
            }

            return $this->write(
                $schedule,
                $recipient,
                $current,
                $this->leastBooked($schedule, $candidates, $current?->id),
                $startsAt,
                $endsAt,
                $user,
            );
        });
    }

    /**
     * Lock the schedule's staff (in id order, so two writers never deadlock)
     * and the recipient, and hand back the schedule.
     */
    private function lock(InvitationRecipient $recipient): BookingSchedule
    {
        InvitationRecipient::whereKey($recipient->id)->lockForUpdate()->first();

        $schedule = $recipient->invitation->bookingSchedule;

        if ($schedule === null) {
            throw ValidationException::withMessages(['starts_at' => __('invitations.no_schedule')]);
        }

        Staff::whereIn('id', $schedule->staff->pluck('id'))->orderBy('id')->lockForUpdate()->get();

        return $schedule;
    }

    private function overlaps(int $staffId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreBookingId): bool
    {
        return Booking::live()
            ->where('staff_id', $staffId)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->exists();
    }

    /**
     * The candidate with the fewest live bookings on this schedule; on a tie,
     * the one first in the schedule's staff list.
     *
     * @param  list<int>  $candidates  in tie-break order
     */
    private function leastBooked(BookingSchedule $schedule, array $candidates, ?int $ignoreBookingId): int
    {
        $counts = $schedule->bookings()
            ->live()
            ->whereIn('staff_id', $candidates)
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->selectRaw('staff_id, count(*) as aggregate')
            ->groupBy('staff_id')
            ->pluck('aggregate', 'staff_id');

        $order = array_flip($schedule->staff->pluck('id')->all());

        usort($candidates, fn (int $a, int $b) => [(int) ($counts[$a] ?? 0), $order[$a] ?? PHP_INT_MAX]
            <=> [(int) ($counts[$b] ?? 0), $order[$b] ?? PHP_INT_MAX]);

        return $candidates[0];
    }

    private function write(
        BookingSchedule $schedule,
        InvitationRecipient $recipient,
        ?Booking $current,
        int $staffId,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?User $user,
    ): Booking {
        $corporation = $recipient->invitation->corporation;

        if ($current !== null) {
            $from = ['staff_id' => $current->staff_id, 'starts_at' => $current->starts_at->toIso8601String()];

            $current->update([
                'staff_id' => $staffId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'booked_by_user_id' => $user?->id,
            ]);

            EventRecorder::record($corporation, 'booking.changed', subject: $current, actor: $user, payload: [
                'recipient_id' => $recipient->id,
                'from' => $from,
                'to' => ['staff_id' => $staffId, 'starts_at' => $startsAt->toIso8601String()],
            ]);

            return $current;
        }

        $booking = Booking::create([
            'corporation_id' => $corporation->id,
            'booking_schedule_id' => $schedule->id,
            'invitation_recipient_id' => $recipient->id,
            'staff_id' => $staffId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'booked_by_user_id' => $user?->id,
        ]);

        EventRecorder::record($corporation, 'booking.created', subject: $booking, actor: $user, payload: [
            'recipient_id' => $recipient->id,
            'staff_id' => $staffId,
            'starts_at' => $startsAt->toIso8601String(),
        ]);

        return $booking;
    }
}
