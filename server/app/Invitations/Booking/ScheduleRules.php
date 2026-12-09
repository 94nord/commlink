<?php

namespace App\Invitations\Booking;

/**
 * A booking schedule's rules as plain values, so the calculator needs no
 * database. Built by BookingSchedule::rules().
 *
 * Day and break rows carry wall-clock times ('H:i') in $timezone. A row with
 * a staff_id applies to that person only:
 *  - days: a person with days of their own works only those; everyone else
 *    works the shared days (staff_id null).
 *  - breaks: a person gets the shared breaks plus their own. A break with a
 *    null date applies on every day.
 */
final readonly class ScheduleRules
{
    /**
     * @param  list<int>  $staffIds  in tie-break order
     * @param  list<array{staff_id: ?int, date: string, starts_at: string, ends_at: string}>  $days
     * @param  list<array{staff_id: ?int, date: ?string, starts_at: string, ends_at: string}>  $breaks
     */
    public function __construct(
        public int $visitMinutes,
        public int $gapMinutes,
        public int $roundingMinutes,
        public string $timezone,
        public array $staffIds,
        public array $days,
        public array $breaks,
    ) {}
}
