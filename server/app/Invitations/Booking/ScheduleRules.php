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

    /**
     * From the schedule part of a draft as the API takes it — so a preview
     * can compute free times for rules nobody has saved yet.
     *
     * @param  array{visit_minutes: int, gap_minutes?: int, rounding_minutes?: int, staff_ids?: list<int>, days?: list<array<string, mixed>>, breaks?: list<array<string, mixed>>}  $schedule
     */
    public static function fromArray(array $schedule, string $timezone): self
    {
        $row = fn (array $item, bool $dated) => [
            'staff_id' => isset($item['staff_id']) ? (int) $item['staff_id'] : null,
            'date' => $dated ? (string) $item['date'] : (isset($item['date']) ? (string) $item['date'] : null),
            'starts_at' => (string) $item['starts_at'],
            'ends_at' => (string) $item['ends_at'],
        ];

        return new self(
            visitMinutes: (int) $schedule['visit_minutes'],
            gapMinutes: (int) ($schedule['gap_minutes'] ?? 0),
            roundingMinutes: (int) ($schedule['rounding_minutes'] ?? 15),
            timezone: $timezone,
            staffIds: array_values(array_map('intval', $schedule['staff_ids'] ?? [])),
            days: array_values(array_map(fn (array $day) => $row($day, true), $schedule['days'] ?? [])),
            breaks: array_values(array_map(fn (array $break) => $row($break, false), $schedule['breaks'] ?? [])),
        );
    }
}
