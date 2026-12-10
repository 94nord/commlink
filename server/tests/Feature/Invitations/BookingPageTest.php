<?php

namespace Tests\Feature\Invitations;

use App\Enums\AddressType;
use App\Enums\InvitationStatus;
use App\Enums\MessageDirection;
use App\Enums\Module;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\Booking;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Message;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slice 5 of docs/invitations-plan.md: the recipient's booking page behind
 * their link — no account, the token is the authority.
 *
 * One invitation sent to Ole: Tuesday 2027-01-12, 10:00–12:00 Copenhagen
 * time, one-hour visits, 24 hours' notice. "Now" is a week earlier.
 */
class BookingPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Invitation $invitation;

    private InvitationRecipient $ole;

    private string $token;

    /** @var object{sent: list<OutboundEmail>} */
    private object $transport;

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
        $mads = Staff::factory()->for($corporation)->create(['name' => 'Mads']);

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

        $id = $this->actingAs($this->user)->postJson('/api/invitations', [
            'title' => 'Inspektion, Vestergade 4',
            'subject' => 'Inspektion af {adresse}',
            'body_html' => '<p>Kære {navn}</p><p>{link}</p>',
            'deadline' => '2027-01-11T23:59',
            'schedule' => [
                'visit_minutes' => 60,
                'gap_minutes' => 0,
                'rounding_minutes' => 60,
                'notice_hours' => 24,
                'staff_ids' => [$mads->id],
                'days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']],
                'breaks' => [],
            ],
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th']],
        ])->json('invitation.id');
        $this->actingAs($this->user)->postJson("/api/invitations/{$id}/send")->assertOk();

        $this->invitation = Invitation::findOrFail($id);
        $this->ole = InvitationRecipient::sole();
        $this->token = $this->ole->token;
        $this->transport->sent = [];

        // The page is opened by somebody with no session at all.
        auth()->forgetGuards();
    }

    public function test_the_page_shows_the_firm_the_address_and_the_free_times()
    {
        $this->getJson("/api/b/{$this->token}")
            ->assertOk()
            ->assertJsonPath('corporation.name', $this->user->corporation->name)
            ->assertJsonPath('address', 'Vestergade 4, 3. th')
            ->assertJsonPath('timezone', 'Europe/Copenhagen')
            ->assertJsonPath('state', 'open')
            ->assertJsonPath('booking', null)
            ->assertJsonPath('deadline_at', '2027-01-11T23:59:00+01:00')
            ->assertJsonPath('days.0.date', '2027-01-12')
            ->assertJsonPath('days.0.times', ['2027-01-12T10:00:00+01:00', '2027-01-12T11:00:00+01:00'])
            // Not who it was sent to, and not the firm's own label for it.
            ->assertJsonMissing(['name' => 'Ole Madsen'])
            ->assertDontSee('Inspektion, Vestergade 4');
    }

    public function test_booking_makes_the_booking_tells_the_firm_and_confirms_by_email()
    {
        $conversation = $this->ole->customer->conversation;
        $before = $conversation->only(['last_message_at', 'last_message_id', 'awaiting_since']);

        $this->book('2027-01-12T10:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('booking.starts_at', '2027-01-12T10:00:00+01:00')
            ->assertJsonPath('booking.can_change', true);

        $this->assertSame(1, Booking::whereNull('cancelled_at')->count());

        $line = Message::whereNull('channel')->sole();
        $this->assertSame($conversation->id, $line->conversation_id);
        $this->assertSame(MessageDirection::Outbound, $line->direction);
        $this->assertSame('created', $line->channel_data['kind']);
        $this->assertSame('Ole Madsen bookede tirsdag 12. januar kl. 10:00.', $line->body);
        $this->assertEquals($before, $conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']));

        $email = $this->transport->sent[0];
        $this->assertSame('ole@example.com', $email->to);
        $this->assertSame('Inspektion af Vestergade 4, 3. th', $email->subject);
        $this->assertStringContainsString('Vi kommer tirsdag 12. januar kl. 10:00', $email->text);
        $this->assertStringContainsString('/b/'.$this->token, $email->text);
        // On the invitation's own thread, as a reply to it.
        $this->assertSame($this->ole->message->thread_id, Message::where('channel', 'email')->latest('id')->first()->thread_id);
        $this->assertNotNull($email->inReplyTo);
    }

    public function test_booking_again_moves_the_booking()
    {
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();
        $this->book('2027-01-12T11:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('booking.starts_at', '2027-01-12T11:00:00+01:00');

        $this->assertSame(1, Booking::count());
        $this->assertSame(['created', 'changed'], Message::whereNull('channel')->orderBy('id')->get()->pluck('channel_data.kind')->all());
        $this->assertStringContainsString('Din tid er flyttet', $this->transport->sent[1]->text);
    }

    public function test_cancelling_frees_the_time_and_allows_booking_again()
    {
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();

        $this->deleteJson("/api/b/{$this->token}/booking")
            ->assertOk()
            ->assertJsonPath('booking', null)
            ->assertJsonPath('days.0.times.0', '2027-01-12T10:00:00+01:00');

        $this->assertStringContainsString('er aflyst', $this->transport->sent[1]->text);
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();
    }

    public function test_a_time_taken_meanwhile_is_refused()
    {
        Booking::create([
            'corporation_id' => $this->invitation->corporation_id,
            'booking_schedule_id' => $this->invitation->bookingSchedule->id,
            'invitation_recipient_id' => InvitationRecipient::factory()->create([
                'corporation_id' => $this->invitation->corporation_id,
                'invitation_id' => $this->invitation->id,
            ])->id,
            'staff_id' => $this->invitation->bookingSchedule->staff->first()->id,
            'starts_at' => CarbonImmutable::parse('2027-01-12 10:00', 'Europe/Copenhagen'),
            'ends_at' => CarbonImmutable::parse('2027-01-12 11:00', 'Europe/Copenhagen'),
        ]);

        $this->book('2027-01-12T10:00:00+01:00')->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->assertSame([], $this->transport->sent);
    }

    public function test_within_the_notice_the_booking_is_fixed()
    {
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-01-11 12:00', 'Europe/Copenhagen')->utc());
        $this->invitation->update(['deadline_at' => null]);

        $this->getJson("/api/b/{$this->token}")->assertJsonPath('booking.can_change', false);
        $this->deleteJson("/api/b/{$this->token}/booking")->assertUnprocessable();
    }

    public function test_after_the_deadline_the_page_is_read_only()
    {
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-01-12 00:30', 'Europe/Copenhagen')->utc());
        $this->invitation->bookingSchedule->update(['notice_hours' => 0]);

        $this->getJson("/api/b/{$this->token}")
            ->assertJsonPath('state', 'after_deadline')
            ->assertJsonPath('days', [])
            ->assertJsonPath('booking.can_change', false);

        $this->book('2027-01-12T11:00:00+01:00')->assertUnprocessable();
        $this->deleteJson("/api/b/{$this->token}/booking")->assertUnprocessable();
    }

    public function test_a_closed_invitation_is_read_only()
    {
        $this->invitation->update(['status' => InvitationStatus::Closed, 'closed_at' => now()]);

        $this->getJson("/api/b/{$this->token}")->assertJsonPath('state', 'closed')->assertJsonPath('days', []);
        $this->book('2027-01-12T10:00:00+01:00')->assertUnprocessable();
    }

    public function test_an_unknown_or_expired_link_is_not_found()
    {
        $this->getJson('/api/b/nope')->assertNotFound();

        $this->ole->update(['token_expires_at' => now()->subMinute()]);
        $this->getJson("/api/b/{$this->token}")->assertNotFound();
    }

    public function test_the_link_stops_working_when_the_module_is_switched_off()
    {
        $this->user->corporation->modules()->where('module', Module::Invitations)->delete();

        $this->getJson("/api/b/{$this->token}")->assertNotFound();
    }

    public function test_the_timeline_shows_the_booking_as_a_line()
    {
        $this->book('2027-01-12T10:00:00+01:00')->assertOk();
        $conversation = $this->ole->customer->conversation;

        $messages = $this->actingAs($this->user)->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->json('conversation.messages');

        $line = collect($messages)->firstWhere('bookingNotice', '!=', null);
        $this->assertSame('created', $line['bookingNotice']['kind']);
        $this->assertSame('Inspektion, Vestergade 4', $line['bookingNotice']['invitationTitle']);
    }

    private function book(string $startsAt)
    {
        return $this->postJson("/api/b/{$this->token}/booking", ['starts_at' => $startsAt]);
    }
}
