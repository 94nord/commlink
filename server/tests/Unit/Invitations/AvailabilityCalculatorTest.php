<?php

namespace Tests\Unit\Invitations;

use App\Invitations\Booking\AvailabilityCalculator;
use App\Invitations\Booking\FreeTimes;
use App\Invitations\Booking\ScheduleRules;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The pure half of slice 2 (docs/invitations-plan.md, decisions 11–14): rules
 * and bookings in, free times out. No database, no clock.
 *
 * 2027-01-12 is a Tuesday; Copenhagen is UTC+1 then. Times are asserted as
 * local wall-clock times, the way a recipient would read them.
 */
class AvailabilityCalculatorTest extends TestCase
{
    private const TZ = 'Europe/Copenhagen';

    private const MADS = 1;

    private const LARS = 2;

    public function test_a_window_is_packed_with_visits_from_its_start()
    {
        $free = $this->calculate($this->rules(visit: 45));

        $this->assertSame(['10:00', '10:45'], $this->times($free, self::MADS));
    }

    public function test_a_break_is_never_offered()
    {
        $free = $this->calculate($this->rules(
            visit: 60,
            rounding: 60,
            window: ['10:00', '14:00'],
            breaks: [['staff_id' => null, 'date' => null, 'starts_at' => '12:00', 'ends_at' => '13:00']],
        ));

        $this->assertSame(['10:00', '11:00', '13:00'], $this->times($free, self::MADS));
    }

    public function test_a_break_on_one_date_leaves_the_other_days_alone()
    {
        $free = $this->calculate($this->rules(
            visit: 60,
            rounding: 60,
            days: [
                ['staff_id' => null, 'date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00'],
                ['staff_id' => null, 'date' => '2027-01-13', 'starts_at' => '10:00', 'ends_at' => '12:00'],
            ],
            breaks: [['staff_id' => null, 'date' => '2027-01-13', 'starts_at' => '11:00', 'ends_at' => '12:00']],
        ));

        $this->assertSame(
            ['2027-01-12 10:00', '2027-01-12 11:00', '2027-01-13 10:00'],
            $this->times($free, self::MADS, 'Y-m-d H:i'),
        );
    }

    public function test_the_gap_separates_consecutive_visits()
    {
        $free = $this->calculate($this->rules(visit: 30, gap: 15, rounding: 0));

        $this->assertSame(['10:00', '10:45', '11:30'], $this->times($free, self::MADS));
    }

    public function test_free_times_reflow_around_a_booking_at_each_rounding()
    {
        // A custom booking 10:00–10:40 leaves 10:40–12:00 free.
        $busy = [self::MADS => [$this->span('10:00', '10:40')]];

        $expected = [
            0 => ['10:40', '11:10'],
            15 => ['10:45', '11:15'],
            30 => ['11:00', '11:30'],
            60 => ['11:00'],
        ];

        foreach ($expected as $rounding => $times) {
            $free = $this->calculate($this->rules(visit: 30, rounding: $rounding), $busy);

            $this->assertSame($times, $this->times($free, self::MADS), "rounding {$rounding}");
        }
    }

    public function test_a_booking_is_padded_by_the_gap_on_both_sides()
    {
        $busy = [self::MADS => [$this->span('11:00', '11:30')]];

        $free = $this->calculate($this->rules(visit: 30, gap: 15), $busy);

        // 10:30 would end right at the booking, with no gap before it, and
        // 11:45 leaves no room for a visit before noon.
        $this->assertSame(['10:00'], $this->times($free, self::MADS));
    }

    public function test_a_staff_member_with_days_of_their_own_works_only_those()
    {
        $free = $this->calculate($this->rules(
            visit: 60,
            rounding: 60,
            days: [
                ['staff_id' => null, 'date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00'],
                ['staff_id' => null, 'date' => '2027-01-13', 'starts_at' => '10:00', 'ends_at' => '12:00'],
                ['staff_id' => self::LARS, 'date' => '2027-01-13', 'starts_at' => '10:00', 'ends_at' => '11:00'],
            ],
        ));

        $this->assertSame(
            ['2027-01-12 10:00', '2027-01-12 11:00', '2027-01-13 10:00', '2027-01-13 11:00'],
            $this->times($free, self::MADS, 'Y-m-d H:i'),
        );
        $this->assertSame(['2027-01-13 10:00'], $this->times($free, self::LARS, 'Y-m-d H:i'));
    }

    public function test_a_staff_members_own_break_applies_only_to_them()
    {
        $free = $this->calculate($this->rules(
            visit: 60,
            rounding: 60,
            breaks: [['staff_id' => self::LARS, 'date' => null, 'starts_at' => '11:00', 'ends_at' => '12:00']],
        ));

        $this->assertSame(['10:00', '11:00'], $this->times($free, self::MADS));
        $this->assertSame(['10:00'], $this->times($free, self::LARS));
    }

    public function test_not_before_hides_times_without_shifting_the_rest()
    {
        $free = $this->calculate(
            $this->rules(visit: 30, gap: 10, rounding: 0),
            notBefore: $this->at('10:05'),
        );

        // Packed from 10:00 regardless of the clock: 10:00, 10:40, 11:20.
        $this->assertSame(['10:40', '11:20'], $this->times($free, self::MADS));
    }

    public function test_the_pool_is_the_union_and_knows_who_is_free()
    {
        $busy = [self::MADS => [$this->span('10:00', '11:00')]];

        $free = $this->calculate($this->rules(visit: 60, rounding: 60), $busy);

        $this->assertSame(['10:00', '11:00'], array_map(
            fn (CarbonImmutable $time) => $time->setTimezone(self::TZ)->format('H:i'),
            $free->pooled(),
        ));
        $this->assertSame([self::LARS], $free->staffAt($this->at('10:00')));
        $this->assertSame([self::MADS, self::LARS], $free->staffAt($this->at('11:00')));
        $this->assertSame([], $free->staffAt($this->at('10:30')));
        $this->assertSame(3, $free->count());
    }

    public function test_a_window_too_short_for_a_visit_offers_nothing()
    {
        $free = $this->calculate($this->rules(visit: 90, window: ['10:00', '11:00']));

        $this->assertSame([], $this->times($free, self::MADS));
    }

    /**
     * @param  list<string>  $window
     * @param  ?list<array<string, mixed>>  $days
     * @param  list<array<string, mixed>>  $breaks
     */
    private function rules(
        int $visit,
        int $gap = 0,
        int $rounding = 15,
        array $window = ['10:00', '12:00'],
        ?array $days = null,
        array $breaks = [],
    ): ScheduleRules {
        return new ScheduleRules(
            visitMinutes: $visit,
            gapMinutes: $gap,
            roundingMinutes: $rounding,
            timezone: self::TZ,
            staffIds: [self::MADS, self::LARS],
            days: $days ?? [['staff_id' => null, 'date' => '2027-01-12', 'starts_at' => $window[0], 'ends_at' => $window[1]]],
            breaks: $breaks,
        );
    }

    /**
     * @param  array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $busy
     */
    private function calculate(ScheduleRules $rules, array $busy = [], ?CarbonImmutable $notBefore = null): FreeTimes
    {
        return (new AvailabilityCalculator)->freeTimes($rules, $busy, $notBefore ?? $this->at('00:00'));
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2027-01-12 {$time}", self::TZ);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function span(string $from, string $to): array
    {
        return [$this->at($from), $this->at($to)];
    }

    /**
     * @return list<string>
     */
    private function times(FreeTimes $free, int $staffId, string $format = 'H:i'): array
    {
        return array_map(
            fn (CarbonImmutable $time) => $time->setTimezone(self::TZ)->format($format),
            $free->byStaff[$staffId],
        );
    }
}
