<?php

namespace App\Invitations\Booking;

use App\Models\Booking;
use Carbon\CarbonImmutable;

/**
 * Which bookings a schedule's rules no longer cover — "2 bookinger ligger nu
 * uden for tidsrummet" (docs/invitations-plan.md, decision 15). Such a
 * booking stays; the admin is warned and moves it by hand.
 *
 * A booking is outside when its inspector is no longer on the schedule, when
 * no window that person works on that date holds it whole, or when it runs
 * into a break that applies to them. The rules are read as the calculator
 * reads them: a person with days of their own works only those.
 */
final class OutsideWindow
{
    /**
     * @param  iterable<Booking>  $bookings
     * @return list<Booking>
     */
    public function filter(ScheduleRules $rules, iterable $bookings): array
    {
        $outside = [];

        foreach ($bookings as $booking) {
            if ($this->isOutside($rules, $booking)) {
                $outside[] = $booking;
            }
        }

        return $outside;
    }

    public function isOutside(ScheduleRules $rules, Booking $booking): bool
    {
        $staffId = $booking->staff_id;

        if (! in_array($staffId, $rules->staffIds, true)) {
            return true;
        }

        $date = $booking->starts_at->setTimezone($rules->timezone)->format('Y-m-d');
        $start = $booking->starts_at->getTimestamp();
        $end = $booking->ends_at->getTimestamp();

        $own = array_filter($rules->days, fn (array $day) => $day['staff_id'] === $staffId);
        $days = $own !== [] ? $own : array_filter($rules->days, fn (array $day) => $day['staff_id'] === null);

        $held = false;
        foreach ($days as $day) {
            if ($day['date'] !== $date) {
                continue;
            }
            [$from, $to] = $this->interval($rules->timezone, $date, $day['starts_at'], $day['ends_at']);
            if ($start >= $from && $end <= $to) {
                $held = true;
                break;
            }
        }

        if (! $held) {
            return true;
        }

        foreach ($rules->breaks as $break) {
            if ($break['staff_id'] !== null && $break['staff_id'] !== $staffId) {
                continue;
            }
            if ($break['date'] !== null && $break['date'] !== $date) {
                continue;
            }
            [$from, $to] = $this->interval($rules->timezone, $date, $break['starts_at'], $break['ends_at']);
            if ($start < $to && $end > $from) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function interval(string $timezone, string $date, string $from, string $to): array
    {
        return [
            CarbonImmutable::parse("{$date} {$from}", $timezone)->getTimestamp(),
            CarbonImmutable::parse("{$date} {$to}", $timezone)->getTimestamp(),
        ];
    }
}
