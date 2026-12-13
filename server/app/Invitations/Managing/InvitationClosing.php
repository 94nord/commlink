<?php

namespace App\Invitations\Managing;

use App\Enums\InvitationStatus;
use App\Models\Invitation;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing and reopening an invitation (decision 22). Closed means the links
 * are read-only and show no free times; bookings are kept. It happens by
 * hand, or on its own once the last visit day is over.
 *
 * Reopening after the last visit day sticks: `reopened_at` tells the
 * scheduled close it has already been overruled.
 */
class InvitationClosing
{
    public function close(Invitation $invitation, ?User $user): Invitation
    {
        return DB::transaction(function () use ($invitation, $user) {
            $invitation = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);

            if ($invitation->status === InvitationStatus::Closed) {
                return $invitation;
            }

            if ($invitation->status !== InvitationStatus::Sent) {
                throw ValidationException::withMessages(['status' => __('invitations.not_sent')]);
            }

            $invitation->update(['status' => InvitationStatus::Closed, 'closed_at' => CarbonImmutable::now()]);

            EventRecorder::record($invitation->corporation, 'invitation.closed', subject: $invitation, actor: $user, payload: [
                'automatic' => $user === null,
            ]);

            return $invitation;
        });
    }

    public function reopen(Invitation $invitation, User $user): Invitation
    {
        return DB::transaction(function () use ($invitation, $user) {
            $invitation = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);

            if ($invitation->status === InvitationStatus::Sent) {
                return $invitation;
            }

            if ($invitation->status !== InvitationStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('invitations.not_sent')]);
            }

            $invitation->update([
                'status' => InvitationStatus::Sent,
                'closed_at' => null,
                'reopened_at' => CarbonImmutable::now(),
            ]);

            EventRecorder::record($invitation->corporation, 'invitation.reopened', subject: $invitation, actor: $user);

            return $invitation;
        });
    }

    /**
     * Closes every sent invitation whose last visit day is over, unless it
     * was reopened by hand after that. Returns how many it closed.
     */
    public function closeFinished(CarbonImmutable $now): int
    {
        $closed = 0;

        Invitation::query()
            ->where('status', InvitationStatus::Sent)
            ->with('bookingSchedule.days')
            ->each(function (Invitation $invitation) use ($now, &$closed) {
                $end = self::lastDayEnd($invitation);

                if ($end === null || $end->gt($now)) {
                    return;
                }

                if ($invitation->reopened_at !== null && $invitation->reopened_at->gte($end)) {
                    return;
                }

                $this->close($invitation, null);
                $closed++;
            });

        return $closed;
    }

    /**
     * Local midnight after the last visit day, or null for a schedule with
     * no days.
     */
    public static function lastDayEnd(Invitation $invitation): ?CarbonImmutable
    {
        $schedule = $invitation->bookingSchedule;
        $last = $schedule?->days->max('date');

        if ($last === null) {
            return null;
        }

        return CarbonImmutable::parse($last->format('Y-m-d'), $schedule->timezone)->addDay()->startOfDay();
    }
}
