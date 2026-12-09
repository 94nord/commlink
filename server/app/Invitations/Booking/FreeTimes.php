<?php

namespace App\Invitations\Booking;

use Carbon\CarbonImmutable;

/**
 * What the calculator found: the start of every free visit, per staff member.
 */
final readonly class FreeTimes
{
    /**
     * @param  array<int, list<CarbonImmutable>>  $byStaff  keyed by staff id, in tie-break order
     */
    public function __construct(public array $byStaff) {}

    /**
     * The pooled list a recipient sees: every start at least one staff
     * member is free at, once, in order.
     *
     * @return list<CarbonImmutable>
     */
    public function pooled(): array
    {
        $starts = [];

        foreach ($this->byStaff as $times) {
            foreach ($times as $time) {
                $starts[$time->getTimestamp()] = $time;
            }
        }

        ksort($starts);

        return array_values($starts);
    }

    /**
     * The staff members free at exactly this start, in tie-break order.
     *
     * @return list<int>
     */
    public function staffAt(CarbonImmutable $start): array
    {
        $staffIds = [];

        foreach ($this->byStaff as $staffId => $times) {
            foreach ($times as $time) {
                if ($time->getTimestamp() === $start->getTimestamp()) {
                    $staffIds[] = $staffId;
                    break;
                }
            }
        }

        return $staffIds;
    }

    /**
     * How many visits are free in all, counting each staff member's own —
     * "96 tider" for three inspectors with 32 each.
     */
    public function count(): int
    {
        return array_sum(array_map('count', $this->byStaff));
    }
}
