<?php

namespace Tests\Feature\Invitations;

use App\Enums\AddressType;
use App\Enums\CustomerKind;
use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Enums\Module;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Message;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The first half of slice 6 of docs/invitations-plan.md: an invitation's own
 * page after sending — counts and recipients, closing and reopening, adding
 * and removing recipients — and what erasing a customer does to it.
 *
 * One invitation sent to Ole: Tuesday 2027-01-12, 10:00–12:00 Copenhagen
 * time, one-hour visits, 24 hours' notice. "Now" is a week earlier.
 */
class ManageInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Invitation $invitation;

    private InvitationRecipient $ole;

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
            'deadline' => null,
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
        $this->transport->sent = [];
    }

    public function test_the_page_counts_the_recipients_and_says_where_each_stands()
    {
        $this->bookAsOle('2027-01-12T10:00:00+01:00');
        $this->add([['email' => 'bo@example.com', 'name' => 'Bo Berg', 'address' => 'Vestergade 4, 1. tv']]);

        $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}")
            ->assertOk()
            ->assertJsonPath('invitation.counts', [
                'recipients' => 2,
                'booked' => 1,
                'not_answered' => 1,
                'cancelled' => 0,
                'failed' => 0,
                'free' => 1,
            ])
            ->assertJsonPath('invitation.recipients.0.booking_state', 'booked')
            ->assertJsonPath('invitation.recipients.0.booking.starts_at', '2027-01-12T10:00:00+01:00')
            ->assertJsonPath('invitation.recipients.0.booking.staff', 'Mads')
            ->assertJsonPath('invitation.recipients.0.conversation_id', $this->ole->customer->conversation->id)
            ->assertJsonPath('invitation.recipients.1.booking_state', 'not_answered');
    }

    public function test_closing_makes_the_links_read_only_and_reopening_opens_them_again()
    {
        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/close")
            ->assertOk()
            ->assertJsonPath('invitation.status', 'closed');

        $this->getJson("/api/b/{$this->ole->token}")->assertJsonPath('state', 'closed');

        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/reopen")
            ->assertOk()
            ->assertJsonPath('invitation.status', 'sent')
            ->assertJsonPath('invitation.closed_at', null);

        $this->getJson("/api/b/{$this->ole->token}")->assertJsonPath('state', 'open');
        $this->assertDatabaseHas('events', ['type' => 'invitation.closed']);
        $this->assertDatabaseHas('events', ['type' => 'invitation.reopened']);
    }

    public function test_a_draft_cannot_be_closed()
    {
        $this->invitation->update(['status' => InvitationStatus::Draft]);

        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/close")->assertUnprocessable();
    }

    public function test_it_closes_on_its_own_after_the_last_visit_day()
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-12 23:30', 'Europe/Copenhagen')->utc());
        $this->artisan('app:close-finished-invitations')->assertSuccessful();
        $this->assertSame(InvitationStatus::Sent, $this->invitation->fresh()->status);

        $this->travelTo(CarbonImmutable::parse('2027-01-13 00:30', 'Europe/Copenhagen')->utc());
        $this->artisan('app:close-finished-invitations')->assertSuccessful();
        $this->assertSame(InvitationStatus::Closed, $this->invitation->fresh()->status);
    }

    public function test_reopening_after_the_last_visit_day_sticks()
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-13 00:30', 'Europe/Copenhagen')->utc());
        $this->artisan('app:close-finished-invitations');
        $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/reopen")->assertOk();

        $this->travelTo(CarbonImmutable::parse('2027-01-13 02:30', 'Europe/Copenhagen')->utc());
        $this->artisan('app:close-finished-invitations');

        $this->assertSame(InvitationStatus::Sent, $this->invitation->fresh()->status);
    }

    public function test_an_added_recipient_is_sent_the_invitation_at_once()
    {
        $this->add([['email' => 'bo@example.com', 'name' => 'Bo Berg', 'address' => 'Vestergade 4, 1. tv']])
            ->assertJsonPath('added', 1)
            ->assertJsonPath('skipped', 0);

        $bo = Customer::where('name', 'Bo Berg')->sole();
        $this->assertSame('Vestergade 4, 1. tv', $bo->address);
        $this->assertSame('bo@example.com', $this->transport->sent[0]->to);
        $this->assertSame('Inspektion af Vestergade 4, 1. tv', $this->transport->sent[0]->subject);
        $this->assertSame(InvitationRecipientStatus::Sent, InvitationRecipient::where('customer_id', $bo->id)->sole()->status);
    }

    public function test_someone_already_on_it_at_the_same_address_is_skipped()
    {
        $this->add([
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ['customer_id' => $this->ole->customer_id, 'address' => 'Vestergade 4, st.'],
        ])
            ->assertJsonPath('added', 1)
            ->assertJsonPath('skipped', 1);

        $this->assertSame(2, $this->invitation->recipients()->count());
    }

    public function test_a_customer_from_the_list_needs_an_address()
    {
        $corporation = $this->user->corporation;
        $customer = $corporation->customers()->create(['kind' => CustomerKind::Person, 'name' => 'Ida']);
        $customer->identities()->create([
            'corporation_id' => $corporation->id,
            'address_type' => AddressType::Email,
            'value' => 'ida@example.com',
        ]);

        $this->add([['customer_id' => $customer->id, 'address' => null]])->assertUnprocessable()->assertJsonValidationErrors('recipients');
        $this->assertSame(1, $this->invitation->recipients()->count());
    }

    public function test_nobody_can_be_added_to_a_closed_invitation()
    {
        $this->invitation->update(['status' => InvitationStatus::Closed, 'closed_at' => now()]);

        $this->add([['email' => 'bo@example.com', 'name' => 'Bo Berg', 'address' => 'Vestergade 4, 1. tv']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitation');
    }

    public function test_removing_a_recipient_cancels_their_booking_and_kills_their_link()
    {
        $this->bookAsOle('2027-01-12T10:00:00+01:00');
        $this->transport->sent = [];

        $this->actingAs($this->user)->deleteJson("/api/invitations/{$this->invitation->id}/recipients/{$this->ole->id}")
            ->assertOk()
            ->assertJsonPath('invitation.recipients.0.status', 'removed')
            ->assertJsonPath('invitation.counts.recipients', 0)
            ->assertJsonPath('invitation.counts.free', 2);

        $this->assertNotNull(Booking::sole()->cancelled_at);
        $this->getJson("/api/b/{$this->ole->token}")->assertNotFound();
        $this->assertSame([], $this->transport->sent);

        $line = Message::whereNull('channel')->latest('id')->first();
        $this->assertSame('removed_booked', $line->channel_data['kind']);
        $this->assertSame($this->user->name, $line->channel_data['actor']);
    }

    public function test_a_removed_recipient_can_be_added_again()
    {
        $this->actingAs($this->user)->deleteJson("/api/invitations/{$this->invitation->id}/recipients/{$this->ole->id}")->assertOk();

        $this->add([['customer_id' => $this->ole->customer_id, 'address' => 'Vestergade 4, 3. th']])->assertJsonPath('added', 1);
    }

    public function test_erasing_a_customer_cancels_upcoming_bookings_and_empties_their_rows()
    {
        $this->bookAsOle('2027-01-12T10:00:00+01:00');
        $token = $this->ole->token;

        $this->actingAs($this->user)->deleteJson("/api/customers/{$this->ole->customer_id}")->assertNoContent();

        $this->assertNotNull(Booking::sole()->cancelled_at);
        $row = $this->ole->fresh();
        $this->assertNull($row->customer_id);
        $this->assertNull($row->address);
        $this->assertNull($row->token_hash);
        $this->getJson("/api/b/{$token}")->assertNotFound();
    }

    public function test_erasing_a_customer_keeps_a_past_booking_without_a_name()
    {
        $this->bookAsOle('2027-01-12T10:00:00+01:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', 'Europe/Copenhagen')->utc());

        $this->actingAs($this->user)->deleteJson("/api/customers/{$this->ole->customer_id}")->assertNoContent();

        $this->assertNull(Booking::sole()->cancelled_at);
        $this->actingAs($this->user)->getJson("/api/invitations/{$this->invitation->id}")
            ->assertJsonPath('invitation.recipients.0.name', null)
            ->assertJsonPath('invitation.recipients.0.booking_state', 'booked');
    }

    public function test_none_of_it_without_the_module()
    {
        $this->user->corporation->modules()->where('module', Module::Invitations)->delete();

        // Fresh, so the firm's modules are not the ones loaded in setUp.
        $this->actingAs($this->user->fresh())->postJson("/api/invitations/{$this->invitation->id}/close")->assertNotFound();
    }

    public function test_another_firms_invitation_is_not_found()
    {
        $other = User::factory()->admin()->create();
        $other->corporation->modules()->create(['module' => Module::Invitations]);

        $this->actingAs($other)->postJson("/api/invitations/{$this->invitation->id}/close")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/invitations/{$this->invitation->id}/recipients/{$this->ole->id}")->assertNotFound();
    }

    public function test_the_customer_lists_their_invitations_and_their_booking()
    {
        $this->bookAsOle('2027-01-12T10:00:00+01:00');
        // A draft to Ole is not an invitation he has been sent.
        $this->actingAs($this->user)->postJson('/api/invitations', [
            'title' => 'Kladde',
            'deadline' => null,
            'schedule' => [
                'visit_minutes' => 60,
                'gap_minutes' => 0,
                'rounding_minutes' => 60,
                'notice_hours' => 24,
                'staff_ids' => [],
                'days' => [],
                'breaks' => [],
            ],
            'recipients' => [['customer_id' => $this->ole->customer_id, 'email' => null, 'name' => null, 'address' => 'Vestergade 4, 3. th']],
        ])->assertCreated();

        $this->actingAs($this->user)->getJson("/api/customers/{$this->ole->customer_id}/invitations")
            ->assertOk()
            ->assertJsonCount(1, 'invitations')
            ->assertJsonPath('invitations.0.id', $this->invitation->id)
            ->assertJsonPath('invitations.0.title', 'Inspektion, Vestergade 4')
            ->assertJsonPath('invitations.0.address', 'Vestergade 4, 3. th')
            ->assertJsonPath('invitations.0.booking_state', 'booked')
            ->assertJsonPath('invitations.0.booking.starts_at', '2027-01-12T10:00:00+01:00')
            ->assertJsonPath('invitations.0.booking.staff', 'Mads');
    }

    public function test_the_customers_invitations_need_the_module_and_the_firm()
    {
        $stranger = User::factory()->admin()->create();
        $stranger->corporation->modules()->create(['module' => Module::Invitations]);
        $this->actingAs($stranger)->getJson("/api/customers/{$this->ole->customer_id}/invitations")->assertNotFound();

        $this->user->corporation->modules()->where('module', Module::Invitations)->delete();
        $this->actingAs($this->user->fresh())->getJson("/api/customers/{$this->ole->customer_id}/invitations")->assertNotFound();
    }

    private function bookAsOle(string $startsAt): void
    {
        $this->postJson("/api/b/{$this->ole->token}/booking", ['starts_at' => $startsAt])->assertOk();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function add(array $rows)
    {
        return $this->actingAs($this->user)->postJson("/api/invitations/{$this->invitation->id}/recipients", ['recipients' => $rows]);
    }
}
