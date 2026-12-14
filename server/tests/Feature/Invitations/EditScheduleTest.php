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
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Tidsplan tab of slice 6 of docs/invitations-plan.md: a sent
 * invitation's rules edited, with the effect shown first, bookings never
 * moved, and those left outside the window listed until they are moved.
 *
 * One invitation sent to Ole, who has booked 11:00: Tuesday 2027-01-12,
 * 10:00–12:00 Copenhagen time, Mads and Lars, one-hour visits, 24 hours'
 * notice, a deadline the text uses. "Now" is a week earlier.
 */
class EditScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Invitation $invitation;

    private InvitationRecipient $ole;

    private Staff $mads;

    private Staff $lars;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'Europe/Copenhagen')->utc());

        $this->user = User::factory()->admin()->create();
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

        $this->app->instance(EmailTransport::class, new class implements EmailTransport
        {
            public function send(OutboundEmail $email): string
            {
                return $email->messageId;
            }
        });
        $this->app->forgetInstance(ChannelRegistry::class);

        $id = $this->actingAs($this->user)->postJson('/api/invitations', [
            'title' => 'Inspektion, Vestergade 4',
            'subject' => 'Inspektion af {adresse}',
            'body_html' => '<p>Kære {navn}</p><p>Book senest {deadline}.</p><p>{link}</p>',
            'deadline' => '2027-01-11T23:59',
            'schedule' => $this->schedule(),
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th']],
        ])->json('invitation.id');
        $this->actingAs($this->user)->postJson("/api/invitations/{$id}/send")->assertOk();

        $this->invitation = Invitation::findOrFail($id);
        $this->ole = InvitationRecipient::sole();
        $this->postJson("/api/b/{$this->ole->token}/booking", ['starts_at' => '2027-01-12T11:00:00+01:00'])->assertOk();
    }

    public function test_the_preview_says_what_a_change_does_and_saves_nothing()
    {
        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/schedule/preview", [
            'deadline' => '2027-01-11T23:59',
            'schedule' => $this->schedule(['days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '11:00']]]),
        ])
            ->assertOk()
            // Before: Mads 10:00, Lars 10:00 and 11:00. After: 10:00 each.
            ->assertJsonPath('free_before', 3)
            ->assertJsonPath('free_after', 2)
            ->assertJsonPath('outside.0.name', 'Ole Madsen')
            ->assertJsonPath('outside.0.starts_at', '2027-01-12T11:00:00+01:00');

        $this->assertSame('12:00', substr($this->invitation->bookingSchedule->days()->sole()->ends_at, 0, 5));
        $this->assertSame([], $this->showOutside());
    }

    public function test_saving_keeps_the_booking_and_warns_about_it_until_it_is_moved()
    {
        $booking = Booking::sole();

        $this->save(['days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '11:00']]])
            ->assertOk()
            ->assertJsonPath('invitation.schedule.days.0.ends_at', '11:00')
            ->assertJsonPath('invitation.outside_bookings.0.id', $booking->id)
            ->assertJsonPath('invitation.counts.free', 2);

        $this->assertSame('2027-01-12 10:00', $booking->refresh()->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertNull($booking->cancelled_at);
        $this->assertTrue(Event::where('type', 'invitation.schedule_changed')->exists());

        // Moved inside by hand, the warning goes.
        $this->actingAs($this->user)->putJson("/api/invitations/{$this->invitation->id}/bookings/{$booking->id}", [
            'date' => '2027-01-12',
            'time' => '10:00',
            'notify' => false,
        ])->assertOk()->assertJsonPath('invitation.outside_bookings', []);
    }

    public function test_a_break_over_a_booking_puts_it_outside()
    {
        $this->save(['breaks' => [['date' => null, 'starts_at' => '11:30', 'ends_at' => '12:00', 'staff_id' => null]]])->assertOk();

        $this->assertCount(1, $this->showOutside());
    }

    public function test_an_inspector_taken_off_keeps_their_bookings_which_are_then_outside()
    {
        // Ole's booking went to Mads, the first in the list.
        $this->assertSame($this->mads->id, Booking::sole()->staff_id);

        $this->save(['staff_ids' => [$this->lars->id]])->assertOk();

        $this->assertSame('Mads', $this->showOutside()[0]['staff']);
        $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}/calendar")
            ->assertOk()
            ->assertJsonPath('calendar.staff.1.id', $this->mads->id)
            ->assertJsonPath('calendar.staff.1.on_schedule', false)
            ->assertJsonPath('calendar.staff.1.bookings.0.name', 'Ole Madsen');
    }

    public function test_moving_the_last_day_moves_when_the_link_expires()
    {
        $this->save(['days' => [
            ['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00'],
            ['date' => '2027-01-20', 'starts_at' => '10:00', 'ends_at' => '12:00'],
        ]])->assertOk();

        $this->assertSame(
            CarbonImmutable::parse('2027-02-20 00:00', 'Europe/Copenhagen')->utc()->format('Y-m-d H:i'),
            $this->ole->refresh()->token_expires_at->utc()->format('Y-m-d H:i'),
        );
    }

    public function test_the_deadline_cannot_go_while_the_text_uses_it()
    {
        $this->save([], deadline: null)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deadline');

        $this->save([], deadline: '2027-01-13T10:00')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deadline');

        $this->save([], deadline: '2027-01-10T12:00')->assertOk()->assertJsonPath('invitation.deadline', '2027-01-10T12:00');
    }

    public function test_a_draft_is_edited_in_the_form_instead()
    {
        $draft = $this->actingAs($this->user)->postJson('/api/invitations', [
            'title' => 'Kladde',
            'deadline' => null,
            'schedule' => $this->schedule(),
            'recipients' => [],
        ])->json('invitation.id');

        $this->actingAs($this->user)->putJson("/api/invitations/{$draft}/schedule", ['deadline' => null, 'schedule' => $this->schedule()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitation');
    }

    public function test_another_firms_invitation_is_not_found()
    {
        $stranger = User::factory()->admin()->create();
        $stranger->corporation->modules()->create(['module' => Module::Invitations]);

        $this->actingAs($stranger)->putJson("/api/invitations/{$this->invitation->id}/schedule", [
            'deadline' => null,
            'schedule' => $this->schedule(['staff_ids' => []]),
        ])->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function schedule(array $change = []): array
    {
        return $change + [
            'visit_minutes' => 60,
            'gap_minutes' => 0,
            'rounding_minutes' => 60,
            'notice_hours' => 24,
            'staff_ids' => [$this->mads->id, $this->lars->id],
            'days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']],
            'breaks' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function save(array $change, ?string $deadline = '2027-01-11T23:59')
    {
        return $this->actingAs($this->user)->putJson("/api/invitations/{$this->invitation->id}/schedule", [
            'deadline' => $deadline,
            'schedule' => $this->schedule($change),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function showOutside(): array
    {
        return $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}")->json('invitation.outside_bookings');
    }
}
