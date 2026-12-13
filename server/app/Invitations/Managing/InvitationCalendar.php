<?php

namespace App\Invitations\Managing;

use App\Invitations\Booking\Availability;
use App\Models\Booking;
use App\Models\BookingSchedule;
use App\Models\Invitation;
use App\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * One day of an invitation's calendar (slice 6 of docs/invitations-plan.md,
 * "Kalender"): a column per inspector with their window, their breaks, this
 * invitation's bookings, what they are busy with elsewhere, and their free
 * times.
 *
 * Free times are the admin's: from now, without the notice, which binds
 * only the recipient (decision 20). Bookings on other invitations are shown
 * as busy without a name — they are why a stretch has no free time, but
 * they are not this invitation's business.
 *
 * Every clock time is local to the schedule (decision 36): `time` fields
 * are `H:i` in its zone, beside the ISO instant the API acts on.
 */
class InvitationCalendar
{
    public function __construct(private readonly Availability $availability) {}

    /**
     * @return array<string, mixed>
     */
    public function day(Invitation $invitation, ?string $date): array
    {
        $schedule = $invitation->bookingSchedule;
        $schedule->loadMissing(['staff', 'days', 'breaks']);
        $timezone = $schedule->timezone;
        $rules = $schedule->rules();

        $dates = $this->dates($schedule, $timezone);
        $date = $date !== null && $date !== '' ? $date : $this->defaultDate($dates, $timezone);

        $dayStart = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $dayEnd = $dayStart->addDay();

        $bookings = Booking::live()
            ->where('starts_at', '<', $dayEnd->utc())
            ->where('ends_at', '>', $dayStart->utc())
            ->where(fn ($query) => $query
                ->where('booking_schedule_id', $schedule->id)
                ->orWhereIn('staff_id', $rules->staffIds))
            ->with(['recipient.customer.conversation:id,customer_id', 'bookedBy:id,name'])
            ->orderBy('starts_at')
            ->get();

        // An inspector taken off the schedule still holds the bookings they
        // had on it, so they keep a column on the days they do.
        $staffIds = array_values(array_unique([
            ...$rules->staffIds,
            ...$bookings->where('booking_schedule_id', $schedule->id)->pluck('staff_id')->all(),
        ]));
        $staff = Staff::whereIn('id', $staffIds)->get(['id', 'name'])->keyBy('id');
        $free = $this->availability->for($schedule, CarbonImmutable::now())->byStaff;

        return [
            'date' => $date,
            'dates' => $dates,
            'timezone' => $timezone,
            'visit_minutes' => $schedule->visit_minutes,
            'staff' => array_values(array_filter(array_map(function (int $staffId) use ($staff, $rules, $date, $timezone, $bookings, $schedule, $free) {
                $member = $staff->get($staffId);

                if ($member === null) {
                    return null;
                }

                $own = $bookings->where('staff_id', $staffId);

                return [
                    'id' => $staffId,
                    'name' => $member->name,
                    'on_schedule' => in_array($staffId, $rules->staffIds, true),
                    'windows' => $this->windows($rules->days, $staffId, $date),
                    'breaks' => array_values(array_map(
                        fn (array $break) => ['starts_at' => $break['starts_at'], 'ends_at' => $break['ends_at']],
                        array_filter($rules->breaks, fn (array $break) => ($break['staff_id'] === null || $break['staff_id'] === $staffId)
                            && ($break['date'] === null || $break['date'] === $date)),
                    )),
                    'bookings' => $own->where('booking_schedule_id', $schedule->id)
                        ->map(fn (Booking $booking) => $this->presentBooking($booking, $timezone))
                        ->values(),
                    'busy' => $own->where('booking_schedule_id', '!=', $schedule->id)
                        ->map(fn (Booking $booking) => [
                            'starts_at' => $booking->starts_at->setTimezone($timezone)->toIso8601String(),
                            'ends_at' => $booking->ends_at->setTimezone($timezone)->toIso8601String(),
                            'start' => $this->clock($booking->starts_at, $timezone, $date),
                            'end' => $this->clock($booking->ends_at, $timezone, $date),
                        ])
                        ->values(),
                    'free' => array_values(array_map(
                        fn (CarbonImmutable $time) => [
                            'starts_at' => $time->setTimezone($timezone)->toIso8601String(),
                            'start' => $time->setTimezone($timezone)->format('H:i'),
                        ],
                        array_filter($free[$staffId] ?? [], fn (CarbonImmutable $time) => $time->setTimezone($timezone)->format('Y-m-d') === $date),
                    )),
                ];
            }, $staffIds))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentBooking(Booking $booking, string $timezone): array
    {
        $recipient = $booking->recipient;
        $local = $booking->starts_at->setTimezone($timezone);

        return [
            'id' => $booking->id,
            'recipient_id' => $recipient->id,
            'name' => $recipient->customer?->name ?? $recipient->name,
            'address' => $recipient->address,
            'conversation_id' => $recipient->customer?->conversation?->id,
            'booked_by' => $booking->bookedBy?->name,
            'starts_at' => $local->toIso8601String(),
            'ends_at' => $booking->ends_at->setTimezone($timezone)->toIso8601String(),
            'date' => $local->format('Y-m-d'),
            'start' => $local->format('H:i'),
            'end' => $this->clock($booking->ends_at, $timezone, $local->format('Y-m-d')),
            'minutes' => (int) round(($booking->ends_at->getTimestamp() - $booking->starts_at->getTimestamp()) / 60),
        ];
    }

    /**
     * The local clock time of an instant, clamped to the day shown: a
     * booking over midnight runs to 24:00 on its first day and from 00:00 on
     * the next.
     */
    private function clock(CarbonImmutable $time, string $timezone, string $date): string
    {
        $local = $time->setTimezone($timezone);
        $day = $local->format('Y-m-d');

        return match (true) {
            $day < $date => '00:00',
            $day > $date => '24:00',
            default => $local->format('H:i'),
        };
    }

    /**
     * The windows a person works on a date: their own days if they have any
     * at all, else the shared ones — as the calculator reads them.
     *
     * @param  list<array{staff_id: ?int, date: string, starts_at: string, ends_at: string}>  $days
     * @return list<array{starts_at: string, ends_at: string}>
     */
    private function windows(array $days, int $staffId, string $date): array
    {
        $own = array_filter($days, fn (array $day) => $day['staff_id'] === $staffId);
        $rows = $own !== [] ? $own : array_filter($days, fn (array $day) => $day['staff_id'] === null);

        return array_values(array_map(
            fn (array $day) => ['starts_at' => $day['starts_at'], 'ends_at' => $day['ends_at']],
            array_filter($rows, fn (array $day) => $day['date'] === $date),
        ));
    }

    /**
     * Every visit day, and every day this invitation has a booking on — a
     * booking an admin placed off the visit days must still be findable.
     *
     * @return list<string>
     */
    private function dates(BookingSchedule $schedule, string $timezone): array
    {
        $dates = array_column($schedule->rules()->days, 'date');

        foreach ($schedule->bookings()->live()->pluck('starts_at') as $startsAt) {
            $dates[] = CarbonImmutable::parse($startsAt, 'UTC')->setTimezone($timezone)->format('Y-m-d');
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * The first day from today, or the last one when they are all past.
     *
     * @param  list<string>  $dates
     */
    private function defaultDate(array $dates, string $timezone): string
    {
        $today = CarbonImmutable::now($timezone)->format('Y-m-d');

        foreach ($dates as $date) {
            if ($date >= $today) {
                return $date;
            }
        }

        return $dates === [] ? $today : $dates[count($dates) - 1];
    }
}
