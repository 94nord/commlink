<?php

namespace App\Invitations\Booking;

use App\Models\Booking;
use App\Models\BookingSchedule;
use Carbon\CarbonImmutable;

/**
 * The calculator fed from the database: a schedule's rules plus every live
 * booking its staff hold — on any invitation, so nobody is offered twice
 * across two running invitations.
 */
class Availability
{
    public function __construct(private readonly AvailabilityCalculator $calculator) {}

    /**
     * @param  ?int  $ignoreBookingId  a booking to treat as gone — the
     *                                 recipient's own, when they change time
     */
    public function for(BookingSchedule $schedule, CarbonImmutable $notBefore, ?int $ignoreBookingId = null): FreeTimes
    {
        return $this->forRules($schedule->rules(), $notBefore, $ignoreBookingId);
    }

    /**
     * The same for rules that need not be saved — a draft being edited.
     */
    public function forRules(ScheduleRules $rules, CarbonImmutable $notBefore, ?int $ignoreBookingId = null): FreeTimes
    {
        return $this->calculator->freeTimes($rules, $this->busy($rules, $ignoreBookingId), $notBefore);
    }

    /**
     * The live counts the form and the invitation page show.
     *
     * @return array{free: int, booked: int, total: int}
     */
    public function counts(BookingSchedule $schedule, CarbonImmutable $now): array
    {
        $free = $this->for($schedule, $now)->count();
        $booked = $schedule->bookings()->live()->count();

        return ['free' => $free, 'booked' => $booked, 'total' => $free + $booked];
    }

    /**
     * @return array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>
     */
    private function busy(ScheduleRules $rules, ?int $ignoreBookingId): array
    {
        $dates = array_column($rules->days, 'date');

        if ($dates === [] || $rules->staffIds === []) {
            return [];
        }

        // Wide enough for any timezone and any gap; the calculator does the
        // exact work.
        $from = CarbonImmutable::parse(min($dates), 'UTC')->subDays(2);
        $to = CarbonImmutable::parse(max($dates), 'UTC')->addDays(3);

        $busy = [];

        Booking::live()
            ->whereIn('staff_id', $rules->staffIds)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->get(['id', 'staff_id', 'starts_at', 'ends_at'])
            ->each(function (Booking $booking) use (&$busy) {
                $busy[$booking->staff_id][] = [$booking->starts_at, $booking->ends_at];
            });

        return $busy;
    }
}
