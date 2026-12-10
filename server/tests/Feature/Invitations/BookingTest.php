<?php

namespace Tests\Feature\Invitations;

use App\Invitations\Booking\Availability;
use App\Invitations\Booking\BookTime;
use App\Invitations\Booking\CancelBooking;
use App\Models\Booking;
use App\Models\BookingSchedule;
use App\Models\Corporation;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Slice 2 of docs/invitations-plan.md: booking, changing and cancelling
 * against the database — the pool, the tie-break, the notice and the rule
 * that nobody is in two places at once.
 *
 * The schedule: Tuesday 2027-01-12, 10:00–12:00 Copenhagen time, one-hour
 * visits on the hour, Mads and Lars bookable in that order. "Now" is a week
 * earlier unless a test says otherwise.
 */
class BookingTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Europe/Copenhagen';

    private Corporation $corporation;

    private User $admin;

    private Staff $mads;

    private Staff $lars;

    private BookingSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', self::TZ)->utc());

        $this->admin = User::factory()->admin()->create();
        $this->corporation = $this->admin->corporation;
        $this->mads = Staff::factory()->for($this->corporation)->create(['name' => 'Mads']);
        $this->lars = Staff::factory()->for($this->corporation)->create(['name' => 'Lars']);
        $this->schedule = $this->schedule([$this->mads, $this->lars]);
    }

    public function test_a_recipient_books_a_free_time_with_the_first_staff_member_on_a_tie()
    {
        $booking = $this->book($this->recipient(), '10:00');

        $this->assertTrue($booking->staff->is($this->mads));
        $this->assertSame('11:00', $booking->ends_at->setTimezone(self::TZ)->format('H:i'));
        $this->assertNull($booking->booked_by_user_id);
        $this->assertTrue(Event::where('type', 'booking.created')->whereMorphedTo('subject', $booking)->exists());
    }

    public function test_the_pool_assigns_whoever_has_fewest_bookings()
    {
        $this->book($this->recipient(), '10:00');

        $second = $this->book($this->recipient(), '11:00');

        $this->assertTrue($second->staff->is($this->lars));
    }

    public function test_a_time_both_staff_hold_is_refused()
    {
        $this->book($this->recipient(), '10:00');
        $this->book($this->recipient(), '10:00');

        $this->assertRefused(fn () => $this->book($this->recipient(), '10:00'), 'starts_at');
        $this->assertSame(2, Booking::live()->count());
    }

    public function test_a_start_that_is_not_on_offer_is_refused()
    {
        $this->assertRefused(fn () => $this->book($this->recipient(), '10:30'), 'starts_at');
    }

    public function test_free_times_reflow_around_a_custom_admin_booking()
    {
        app(BookTime::class)->asAdmin($this->recipient(), $this->at('10:20'), $this->admin, minutes: 30, staff: $this->mads);

        $free = app(Availability::class)->for($this->schedule, CarbonImmutable::now());

        $this->assertSame(['11:00'], $this->times($free->byStaff[$this->mads->id]));
        $this->assertSame(['10:00', '11:00'], $this->times($free->byStaff[$this->lars->id]));
    }

    public function test_a_booking_left_outside_a_shortened_window_stays()
    {
        $booking = $this->book($this->recipient(), '11:00');

        $this->schedule->days()->update(['ends_at' => '11:00']);

        $this->assertNull($booking->fresh()->cancelled_at);
        $this->assertSame('11:00', $booking->fresh()->starts_at->setTimezone(self::TZ)->format('H:i'));
    }

    public function test_a_staff_member_busy_on_another_invitation_is_not_offered()
    {
        $other = $this->schedule([$this->mads]);
        $this->book($this->recipient($other->invitation), '10:00');

        $free = app(Availability::class)->for($this->schedule->fresh(), CarbonImmutable::now());

        $this->assertSame(['11:00'], $this->times($free->byStaff[$this->mads->id]));
        $this->assertSame(['10:00', '11:00'], $this->times($free->byStaff[$this->lars->id]));
    }

    public function test_the_last_free_time_goes_to_whoever_asks_first()
    {
        // SQLite cannot race two transactions; this pins the rule the row
        // lock enforces on PostgreSQL: the second booking is decided against
        // a fresh computation, never against what the first one saw.
        $this->schedule->staff()->detach($this->lars);
        $this->schedule->days()->update(['ends_at' => '11:00']);

        $this->book($this->recipient(), '10:00');

        $this->assertRefused(fn () => $this->book($this->recipient(), '10:00'), 'starts_at');
    }

    public function test_a_cancelled_time_is_offered_again()
    {
        $booking = $this->book($this->recipient(), '10:00');
        $this->book($this->recipient(), '10:00');

        app(CancelBooking::class)->handle($booking);

        $this->assertNotNull($booking->fresh()->cancelled_at);
        $this->assertTrue(Event::where('type', 'booking.cancelled')->whereMorphedTo('subject', $booking)->exists());

        $again = $this->book($this->recipient(), '10:00');
        $this->assertTrue($again->staff->is($this->mads));
    }

    public function test_cancelling_twice_is_not_an_error()
    {
        $booking = $this->book($this->recipient(), '10:00');

        app(CancelBooking::class)->handle($booking);
        app(CancelBooking::class)->handle($booking);

        $this->assertSame(1, Event::where('type', 'booking.cancelled')->count());
    }

    public function test_changing_moves_the_same_booking()
    {
        $recipient = $this->recipient();
        $booking = $this->book($recipient, '10:00');

        $moved = $this->book($recipient, '11:00');

        $this->assertTrue($moved->is($booking));
        $this->assertSame(1, Booking::where('invitation_recipient_id', $recipient->id)->count());
        $this->assertSame('11:00', $moved->starts_at->setTimezone(self::TZ)->format('H:i'));
        $this->assertTrue(Event::where('type', 'booking.changed')->whereMorphedTo('subject', $booking)->exists());
    }

    public function test_a_recipient_can_change_back_to_their_own_time()
    {
        $this->schedule->staff()->detach($this->lars);
        $recipient = $this->recipient();
        $this->book($recipient, '10:00');

        $same = $this->book($recipient, '10:00');

        $this->assertSame('10:00', $same->starts_at->setTimezone(self::TZ)->format('H:i'));
    }

    public function test_a_recipient_cannot_book_within_the_notice()
    {
        // 23½ hours before 10:00, 24½ before 11:00.
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:30', self::TZ)->utc());

        $this->assertRefused(fn () => $this->book($this->recipient(), '10:00'), 'starts_at');
        $this->assertSame('11:00', $this->book($this->recipient(), '11:00')->starts_at->setTimezone(self::TZ)->format('H:i'));
    }

    public function test_a_time_exactly_at_the_notice_can_be_booked()
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00', self::TZ)->utc());

        $this->assertNotNull($this->book($this->recipient(), '10:00'));
    }

    public function test_a_recipient_cannot_change_or_cancel_within_the_notice_but_an_admin_can()
    {
        $recipient = $this->recipient();
        $booking = $this->book($recipient, '10:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-11 12:00', self::TZ)->utc());

        $this->assertRefused(fn () => $this->book($recipient, '11:00'), 'starts_at');
        $this->assertRefused(fn () => app(CancelBooking::class)->handle($booking), 'booking');

        app(BookTime::class)->asAdmin($recipient, $this->at('11:00'), $this->admin);
        $this->assertSame('11:00', $booking->fresh()->starts_at->setTimezone(self::TZ)->format('H:i'));

        app(CancelBooking::class)->handle($booking, $this->admin);
        $this->assertNotNull($booking->fresh()->cancelled_at);
    }

    public function test_an_admin_can_book_any_minute_and_length()
    {
        $booking = app(BookTime::class)->asAdmin($this->recipient(), $this->at('10:07'), $this->admin, minutes: 25);

        $this->assertSame('10:07', $booking->starts_at->setTimezone(self::TZ)->format('H:i'));
        $this->assertSame('10:32', $booking->ends_at->setTimezone(self::TZ)->format('H:i'));
        $this->assertTrue($booking->bookedBy->is($this->admin));
    }

    public function test_an_admin_cannot_put_one_person_in_two_places()
    {
        app(BookTime::class)->asAdmin($this->recipient(), $this->at('10:00'), $this->admin, staff: $this->mads);

        $this->assertRefused(
            fn () => app(BookTime::class)->asAdmin($this->recipient(), $this->at('10:30'), $this->admin, staff: $this->mads),
            'staff_id',
        );
    }

    public function test_an_admin_cannot_book_someone_not_on_the_schedule()
    {
        $outsider = Staff::factory()->for($this->corporation)->create();

        $this->assertRefused(
            fn () => app(BookTime::class)->asAdmin($this->recipient(), $this->at('10:00'), $this->admin, staff: $outsider),
            'staff_id',
        );
    }

    public function test_a_booking_is_stored_as_utc_whatever_zone_it_is_given_in()
    {
        $booking = $this->book($this->recipient(), '10:00');

        // Written straight through the model in local time, the trait still
        // stores the instant: 10:00 in Copenhagen is 09:00 UTC in January.
        $booking->update(['starts_at' => $this->at('11:00')]);

        // The raw column, past Eloquent's casts.
        $this->assertSame('2027-01-12 10:00:00', DB::table('bookings')->where('id', $booking->id)->value('starts_at'));
        $this->assertTrue($booking->fresh()->starts_at->eq($this->at('11:00')));
    }

    public function test_a_schedule_takes_its_firms_timezone_and_keeps_it()
    {
        $this->corporation->update(['timezone' => 'Atlantic/Faroe']);

        $schedule = BookingSchedule::factory()
            ->for(Invitation::factory()->for($this->corporation))
            ->create();

        $this->assertSame('Atlantic/Faroe', $schedule->timezone);

        $this->corporation->update(['timezone' => 'Europe/Copenhagen']);

        $this->assertSame('Atlantic/Faroe', $schedule->fresh()->timezone);
    }

    public function test_the_window_follows_the_wall_clock_across_summer_time()
    {
        // Summer time starts on Sunday 2027-03-28: 10:00 is 08:00 UTC there,
        // and was 09:00 UTC the day before.
        $this->schedule->days()->create(['date' => '2027-03-27', 'starts_at' => '10:00', 'ends_at' => '11:00']);
        $this->schedule->days()->create(['date' => '2027-03-28', 'starts_at' => '10:00', 'ends_at' => '11:00']);

        $free = app(Availability::class)->for($this->schedule, CarbonImmutable::parse('2027-03-01', 'UTC'));

        $this->assertSame(
            ['2027-03-27 09:00', '2027-03-28 08:00'],
            array_map(fn (CarbonImmutable $time) => $time->utc()->format('Y-m-d H:i'), $free->byStaff[$this->mads->id]),
        );
    }

    public function test_the_notice_is_counted_in_real_hours_across_summer_time()
    {
        $this->schedule->days()->create(['date' => '2027-03-28', 'starts_at' => '10:00', 'ends_at' => '13:00']);
        $this->travelTo(CarbonImmutable::parse('2027-03-27 10:30', self::TZ)->utc());

        // On the clock 11:00 the next day is 24½ hours away, but the night
        // is an hour short: only 23½ real hours. 12:00 is 24½.
        $sunday = fn (string $time) => CarbonImmutable::parse("2027-03-28 {$time}", self::TZ);

        $this->assertRefused(
            fn () => app(BookTime::class)->asRecipient($this->recipient(), $sunday('11:00')),
            'starts_at',
        );
        $this->assertNotNull(app(BookTime::class)->asRecipient($this->recipient(), $sunday('12:00')));
    }

    public function test_the_counts_add_up()
    {
        $this->book($this->recipient(), '10:00');

        $this->assertSame(
            ['free' => 3, 'booked' => 1, 'total' => 4],
            app(Availability::class)->counts($this->schedule, CarbonImmutable::now()),
        );
    }

    public function test_a_staff_member_with_upcoming_bookings_cannot_be_deleted()
    {
        $booking = $this->book($this->recipient(), '10:00');

        $this->actingAs($this->admin)
            ->deleteJson("/api/staff/{$this->mads->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('staff');

        app(CancelBooking::class)->handle($booking, $this->admin);

        $this->actingAs($this->admin)
            ->deleteJson("/api/staff/{$this->mads->id}")
            ->assertSuccessful();
    }

    public function test_a_past_booking_does_not_block_deleting_a_staff_member()
    {
        $this->book($this->recipient(), '10:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-13 09:00', self::TZ)->utc());

        $this->actingAs($this->admin)
            ->deleteJson("/api/staff/{$this->mads->id}")
            ->assertSuccessful();
    }

    /**
     * @param  list<Staff>  $staff
     */
    private function schedule(array $staff): BookingSchedule
    {
        $schedule = BookingSchedule::factory()
            ->for(Invitation::factory()->sent()->for($this->corporation))
            ->create(['visit_minutes' => 60, 'rounding_minutes' => 60, 'gap_minutes' => 0, 'notice_hours' => 24]);

        foreach ($staff as $position => $member) {
            $schedule->staff()->attach($member, ['position' => $position]);
        }

        $schedule->days()->create(['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']);

        return $schedule;
    }

    private function recipient(?Invitation $invitation = null): InvitationRecipient
    {
        return InvitationRecipient::factory()
            ->for($invitation ?? $this->schedule->invitation)
            ->create(['corporation_id' => $this->corporation->id]);
    }

    private function book(InvitationRecipient $recipient, string $time): Booking
    {
        return app(BookTime::class)->asRecipient($recipient->fresh(), $this->at($time));
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2027-01-12 {$time}", self::TZ);
    }

    /**
     * @param  list<CarbonImmutable>  $times
     * @return list<string>
     */
    private function times(array $times): array
    {
        return array_map(fn (CarbonImmutable $time) => $time->setTimezone(self::TZ)->format('H:i'), $times);
    }

    private function assertRefused(callable $attempt, string $key): void
    {
        try {
            $attempt();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail("Expected the attempt to be refused on '{$key}'.");
    }
}
