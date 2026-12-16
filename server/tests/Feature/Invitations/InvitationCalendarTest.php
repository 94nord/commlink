<?php

namespace Tests\Feature\Invitations;

use App\Enums\AddressType;
use App\Enums\Module;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Message;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The calendar of slice 6 of docs/invitations-plan.md: one day per inspector,
 * and the firm booking, moving and cancelling by hand — each a line in the
 * recipient's conversation, and a confirmation unless "Send besked til
 * beboeren" is unticked.
 *
 * One invitation sent to Ole and Bo: Tuesday 2027-01-12, 10:00–12:00
 * Copenhagen time, Mads then Lars, one-hour visits, 24 hours' notice. "Now"
 * is a week earlier.
 */
class InvitationCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Invitation $invitation;

    private InvitationRecipient $ole;

    private InvitationRecipient $bo;

    private Staff $mads;

    private Staff $lars;

    /** @var object{sent: list<OutboundEmail>} */
    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'Europe/Copenhagen')->utc());

        $this->user = User::factory()->admin()->create(['name' => 'Sebastian']);
        $corporation = $this->user->corporation;
        $corporation->modules()->create(['module' => Module::Invitations]);
        $corporation->modules()->create(['module' => Module::Email]);
        $corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'kontakt@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $this->mads = Staff::factory()->for($corporation)->create(['name' => 'Mads']);
        $this->lars = Staff::factory()->for($corporation)->create(['name' => 'Lars']);

        $this->transport = new class implements EmailTransport
        {
            /** @var list<OutboundEmail> */
            public array $sent = [];

            public function send(OutboundEmail $email): string
            {
                $this->sent[] = $email;

                return $email->messageId;
            }
        };
        $this->app->instance(EmailTransport::class, $this->transport);
        $this->app->forgetInstance(ChannelRegistry::class);

        $this->invitation = $this->sendInvitation('Inspektion, Vestergade 4', [
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ['email' => 'bo@example.com', 'name' => 'Bo Berg', 'address' => 'Vestergade 4, 1. tv'],
        ]);
        [$this->ole, $this->bo] = $this->invitation->recipients()->orderBy('id')->get()->all();
        $this->transport->sent = [];
    }

    public function test_a_day_shows_each_inspector_with_bookings_free_times_and_busy_elsewhere()
    {
        $this->postJson("/api/b/{$this->ole->token}/booking", ['starts_at' => '2027-01-12T10:00:00+01:00'])->assertOk();

        // Lars is booked on another invitation at 11:00: busy here, unnamed.
        $other = $this->sendInvitation('Inspektion, Nørregade 1', [
            ['email' => 'ib@example.com', 'name' => 'Ib Holm', 'address' => 'Nørregade 1'],
        ], [$this->lars->id]);
        $this->bookAs($other->recipients()->sole(), ['date' => '2027-01-12', 'time' => '11:00', 'staff_id' => $this->lars->id], $other);

        $response = $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}/calendar")
            ->assertOk()
            ->assertJsonPath('calendar.date', '2027-01-12')
            ->assertJsonPath('calendar.dates', ['2027-01-12'])
            ->assertJsonPath('calendar.timezone', 'Europe/Copenhagen')
            ->assertJsonPath('calendar.staff.0.name', 'Mads')
            ->assertJsonPath('calendar.staff.0.windows', [['starts_at' => '10:00', 'ends_at' => '12:00']])
            ->assertJsonPath('calendar.staff.0.bookings.0.name', 'Ole Madsen')
            ->assertJsonPath('calendar.staff.0.bookings.0.start', '10:00')
            ->assertJsonPath('calendar.staff.0.bookings.0.end', '11:00')
            ->assertJsonPath('calendar.staff.0.bookings.0.booked_by', null)
            ->assertJsonPath('calendar.staff.0.free.0.start', '11:00')
            ->assertJsonPath('calendar.staff.1.name', 'Lars')
            ->assertJsonPath('calendar.staff.1.bookings', [])
            ->assertJsonPath('calendar.staff.1.busy.0.start', '11:00')
            ->assertJsonPath('calendar.staff.1.free.0.start', '10:00');

        $this->assertCount(1, $response->json('calendar.staff.0.free'));
        $this->assertCount(1, $response->json('calendar.staff.1.free'));
        $this->assertArrayNotHasKey('name', $response->json('calendar.staff.1.busy.0'));
    }

    public function test_an_admin_books_a_custom_time_and_length_and_the_recipient_is_told()
    {
        // 10:30 is off the hourly grid, and 45 minutes is not the visit length.
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:30', 'minutes' => 45, 'staff_id' => $this->mads->id])
            ->assertCreated()
            ->assertJsonPath('invitation.recipients.0.booking.starts_at', '2027-01-12T10:30:00+01:00')
            ->assertJsonPath('invitation.recipients.0.booking.ends_at', '2027-01-12T11:15:00+01:00');

        $booking = Booking::sole();
        $this->assertSame($this->user->id, $booking->booked_by_user_id);
        $this->assertSame($this->mads->id, $booking->staff_id);

        $this->assertSame('Sebastian bookede Ole Madsen tirsdag 12. januar kl. 10:30.', $this->line('admin_created')->body);
        $this->assertSame('Sebastian', $this->line('admin_created')->channel_data['actor']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertStringContainsString('Tak for din booking', $this->transport->sent[0]->text);
    }

    public function test_unticking_send_besked_writes_the_line_but_sends_nothing()
    {
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'notify' => false])->assertCreated();

        $this->assertNotNull($this->line('admin_created'));
        $this->assertSame([], $this->transport->sent);
    }

    public function test_an_admin_is_not_bound_by_the_notice_or_the_window()
    {
        // Tomorrow morning: within the 24 hours' notice, and on no visit day.
        $this->bookAs($this->ole, ['date' => '2027-01-06', 'time' => '08:00', 'notify' => false])->assertCreated();

        $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}/calendar?date=2027-01-06")
            ->assertOk()
            ->assertJsonPath('calendar.dates', ['2027-01-06', '2027-01-12'])
            ->assertJsonPath('calendar.staff.0.bookings.0.start', '08:00');
    }

    public function test_an_admin_cannot_book_or_move_a_time_that_has_passed()
    {
        // The clock stands at 09:00 on 5 January.
        $this->bookAs($this->ole, ['date' => '2027-01-05', 'time' => '08:30', 'notify' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);
        $this->assertSame(0, Booking::count());

        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'notify' => false])->assertCreated();
        $booking = Booking::sole();

        $this->actingAs($this->user)->putJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}", [
            'date' => '2027-01-04',
            'time' => '10:00',
            'notify' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['starts_at']);
        $this->assertSame('2027-01-12 09:00:00', $booking->fresh()->starts_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_moving_to_another_inspector_keeps_the_time_and_length()
    {
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:30', 'minutes' => 45, 'staff_id' => $this->mads->id, 'notify' => false]);
        $booking = Booking::sole();

        $this->actingAs($this->user)->putJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}", [
            'date' => '2027-01-12',
            'time' => '10:30',
            'staff_id' => $this->lars->id,
        ])->assertOk()->assertJsonPath('invitation.recipients.0.booking.staff', 'Lars');

        $booking->refresh();
        $this->assertSame($this->lars->id, $booking->staff_id);
        $this->assertSame('2027-01-12 10:15', $booking->ends_at->utc()->format('Y-m-d H:i'));
        $this->assertNotNull($this->line('admin_changed'));
        $this->assertTrue(Event::where('type', 'booking.changed')->exists());
        $this->assertStringContainsString('Din tid er flyttet', $this->transport->sent[0]->text);
    }

    public function test_one_inspector_cannot_be_in_two_places()
    {
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'staff_id' => $this->mads->id])->assertCreated();

        $this->bookAs($this->bo, ['date' => '2027-01-12', 'time' => '10:30', 'staff_id' => $this->mads->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('staff_id');

        // Without an inspector named, whoever is free takes it.
        $this->bookAs($this->bo, ['date' => '2027-01-12', 'time' => '10:30'])->assertCreated();
        $this->assertSame($this->lars->id, Booking::where('invitation_recipient_id', $this->bo->id)->sole()->staff_id);
    }

    public function test_cancelling_frees_the_time_and_tells_the_recipient_once()
    {
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'notify' => false]);
        $booking = Booking::sole();

        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('invitation.recipients.0.booking_state', 'cancelled');
        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}/cancel")
            ->assertOk();

        $this->assertNotNull($booking->refresh()->cancelled_at);
        $this->assertCount(1, $this->lines('admin_cancelled'));
        $this->assertCount(1, $this->transport->sent);
        $this->assertStringContainsString('er aflyst', $this->transport->sent[0]->text);
    }

    public function test_a_removed_recipient_cannot_be_booked()
    {
        $this->actingAs($this->user)->deleteJson("/api/invitations/{$this->invitation->id}/recipients/{$this->ole->id}")->assertOk();

        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipient_id');
    }

    public function test_a_closed_invitation_can_still_be_booked_by_hand()
    {
        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/close")->assertOk();

        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'notify' => false])->assertCreated();
    }

    public function test_another_firms_invitation_and_bookings_are_not_found()
    {
        $this->bookAs($this->ole, ['date' => '2027-01-12', 'time' => '10:00', 'notify' => false]);
        $booking = Booking::sole();
        $stranger = User::factory()->admin()->create();
        $stranger->corporation->modules()->create(['module' => Module::Invitations]);

        $this->actingAs($stranger)->getJson("/api/invitations/{$this->invitation->id}/calendar")->assertNotFound();
        $this->actingAs($stranger)->postJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}/cancel")->assertNotFound();
        $this->assertNull($booking->refresh()->cancelled_at);
    }

    /**
     * @param  list<array<string, mixed>>  $recipients
     * @param  ?list<int>  $staffIds
     */
    private function sendInvitation(string $title, array $recipients, ?array $staffIds = null): Invitation
    {
        $id = $this->actingAs($this->user)->postJson('/api/invitations', [
            'title' => $title,
            'subject' => 'Inspektion af {adresse}',
            'body_html' => '<p>Kære {navn}</p><p>{link}</p>',
            'deadline' => null,
            'schedule' => [
                'visit_minutes' => 60,
                'gap_minutes' => 0,
                'rounding_minutes' => 60,
                'notice_hours' => 24,
                'staff_ids' => $staffIds ?? [$this->mads->id, $this->lars->id],
                'days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']],
                'breaks' => [],
            ],
            'recipients' => $recipients,
        ])->json('invitation.id');
        $this->actingAs($this->user)->postJson("/api/invitations/{$id}/send")->assertOk();

        return Invitation::findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function bookAs(InvitationRecipient $recipient, array $data, ?Invitation $invitation = null)
    {
        $invitation ??= $this->invitation;

        return $this->actingAs($this->user)->postJson("/api/invitations/{$invitation->id}/bookings", ['recipient_id' => $recipient->id] + $data);
    }

    private function line(string $kind): ?Message
    {
        return $this->lines($kind)->first();
    }

    private function lines(string $kind)
    {
        return Message::all()->filter(fn (Message $message) => ($message->channel_data['kind'] ?? null) === $kind)->values();
    }
}
