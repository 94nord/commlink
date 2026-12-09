<?php

namespace App\Invitations\Booking;

use Carbon\CarbonImmutable;

/**
 * Rules and bookings in, free times out. Pure: no database, no clock — the
 * caller says what "now" is through $notBefore.
 *
 * Per staff member and day: the window, minus the breaks, minus every
 * booking that person holds (from any invitation) padded by the gap on both
 * sides. Each free stretch left is packed with visits from its start: a
 * visit, the gap, the next visit, each start rounded up to the rounding
 * grid (counted from local midnight; 0 = flydende, no rounding).
 *
 * $notBefore filters starts rather than cutting the stretches, so the times
 * on offer do not shift as the clock moves — they only disappear.
 */
final class AvailabilityCalculator
{
    /**
     * @param  array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $busy  live bookings per staff id, as [start, end]
     */
    public function freeTimes(ScheduleRules $rules, array $busy, CarbonImmutable $notBefore): FreeTimes
    {
        $byStaff = [];

        foreach ($rules->staffIds as $staffId) {
            $byStaff[$staffId] = $this->forStaff($rules, $staffId, $busy[$staffId] ?? [], $notBefore);
        }

        return new FreeTimes($byStaff);
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $busy
     * @return list<CarbonImmutable>
     */
    private function forStaff(ScheduleRules $rules, int $staffId, array $busy, CarbonImmutable $notBefore): array
    {
        $own = array_values(array_filter($rules->days, fn (array $day) => $day['staff_id'] === $staffId));
        $days = $own !== []
            ? $own
            : array_values(array_filter($rules->days, fn (array $day) => $day['staff_id'] === null));

        $gap = $rules->gapMinutes * 60;
        $blocked = array_map(
            fn (array $booking) => [$booking[0]->getTimestamp() - $gap, $booking[1]->getTimestamp() + $gap],
            $busy,
        );

        $starts = [];

        foreach ($days as $day) {
            $stretches = [$this->interval($rules->timezone, $day['date'], $day['starts_at'], $day['ends_at'])];

            foreach ($rules->breaks as $break) {
                if ($break['staff_id'] !== null && $break['staff_id'] !== $staffId) {
                    continue;
                }
                if ($break['date'] !== null && $break['date'] !== $day['date']) {
                    continue;
                }
                $stretches = $this->subtract($stretches, $this->interval($rules->timezone, $day['date'], $break['starts_at'], $break['ends_at']));
            }

            foreach ($blocked as $interval) {
                $stretches = $this->subtract($stretches, $interval);
            }

            $midnight = CarbonImmutable::parse($day['date'], $rules->timezone)->startOfDay()->getTimestamp();

            foreach ($stretches as [$from, $to]) {
                foreach ($this->pack($from, $to, $midnight, $rules) as $start) {
                    if ($start >= $notBefore->getTimestamp()) {
                        $starts[$start] = true;
                    }
                }
            }
        }

        ksort($starts);

        return array_map(
            fn (int $start) => CarbonImmutable::createFromTimestamp($start, 'UTC'),
            array_keys($starts),
        );
    }

    /**
     * The visit starts that fit in one free stretch.
     *
     * @return list<int>
     */
    private function pack(int $from, int $to, int $midnight, ScheduleRules $rules): array
    {
        $visit = $rules->visitMinutes * 60;
        $step = $rules->gapMinutes * 60;
        $starts = [];

        if ($visit <= 0) {
            return $starts;
        }

        $start = $this->roundUp($from, $midnight, $rules->roundingMinutes);

        while ($start + $visit <= $to) {
            $starts[] = $start;
            $start = $this->roundUp($start + $visit + $step, $midnight, $rules->roundingMinutes);
        }

        return $starts;
    }

    private function roundUp(int $time, int $midnight, int $roundingMinutes): int
    {
        if ($roundingMinutes <= 0) {
            return $time;
        }

        $grid = $roundingMinutes * 60;

        return $midnight + (int) ceil(($time - $midnight) / $grid) * $grid;
    }

    /**
     * A wall-clock span on one date, as unix timestamps.
     *
     * @return array{0: int, 1: int}
     */
    private function interval(string $timezone, string $date, string $from, string $to): array
    {
        return [
            CarbonImmutable::parse("{$date} {$from}", $timezone)->getTimestamp(),
            CarbonImmutable::parse("{$date} {$to}", $timezone)->getTimestamp(),
        ];
    }

    /**
     * Remove one interval from a list of disjoint ones.
     *
     * @param  list<array{0: int, 1: int}>  $intervals
     * @param  array{0: int, 1: int}  $cut
     * @return list<array{0: int, 1: int}>
     */
    private function subtract(array $intervals, array $cut): array
    {
        [$cutFrom, $cutTo] = $cut;
        $result = [];

        foreach ($intervals as [$from, $to]) {
            if ($cutTo <= $from || $cutFrom >= $to) {
                $result[] = [$from, $to];

                continue;
            }
            if ($cutFrom > $from) {
                $result[] = [$from, $cutFrom];
            }
            if ($cutTo < $to) {
                $result[] = [$cutTo, $to];
            }
        }

        return $result;
    }
}
