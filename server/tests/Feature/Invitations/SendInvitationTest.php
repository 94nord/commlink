<?php

namespace Tests\Feature\Invitations;

use App\Enums\AddressType;
use App\Enums\ConversationStatus;
use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Enums\MessageDirection;
use App\Enums\Module;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Slice 4 of docs/invitations-plan.md: sending an invitation by email.
 *
 * PHPUnit runs the queue inline, so each recipient's job has run by the time
 * the send request answers. Visit day: Tuesday 2027-01-12; "now" is a week
 * earlier.
 */
class SendInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Staff $mads;

    /** @var object{sent: list<OutboundEmail>, failFor: list<string>} */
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
        $this->mads = Staff::factory()->for($corporation)->create(['name' => 'Mads']);

        $this->transport = new class implements EmailTransport
        {
            /** @var list<OutboundEmail> */
            public array $sent = [];

            /** @var list<string> */
            public array $failFor = [];

            public function send(OutboundEmail $email): string
            {
                if (in_array($email->to, $this->failFor, true)) {
                    throw new RuntimeException('Mail server said no');
                }

                $this->sent[] = $email;

                return $email->messageId;
            }
        };

        $this->app->instance(EmailTransport::class, $this->transport);
        $this->app->forgetInstance(ChannelRegistry::class);
    }

    public function test_each_recipient_gets_their_own_email_with_a_personal_link()
    {
        $invitation = $this->draftWith([
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ['email' => 'eva@example.com', 'name' => 'Eva Lund', 'address' => 'Vestergade 4, 1. tv'],
        ], deadline: '2027-01-11T23:59', body: '<p>Kære {navn}</p><p>Svar senest {deadline}</p><p>{link}</p>');

        $this->send($invitation)
            ->assertOk()
            ->assertJsonPath('invitation.status', 'sent')
            ->assertJsonPath('invitation.recipients.0.status', 'sent');

        $this->assertCount(2, $this->transport->sent);

        $email = collect($this->transport->sent)->firstWhere('to', 'ole@example.com');
        $this->assertSame('kontakt@firma.dk', $email->from);
        $this->assertSame('Inspektion af Vestergade 4, 3. th', $email->subject);
        $this->assertStringContainsString('Kære Ole Madsen', $email->html);
        $this->assertStringContainsString('11. januar kl. 23:59', $email->html);

        $recipient = InvitationRecipient::where('email', 'ole@example.com')->sole();
        $this->assertNotNull($recipient->token);
        $this->assertSame($recipient->token_hash, InvitationRecipient::hash($recipient->token));
        $this->assertStringContainsString('/b/'.$recipient->token.'" style=', $email->html);
        // A text-only mail client gets the address, not only the label.
        $this->assertStringContainsString('Book en tid: http', $email->text);
        $this->assertStringContainsString('/b/'.$recipient->token, $email->text);

        // 30 days after midnight following the last visit day, local time.
        $this->assertEquals(
            CarbonImmutable::parse('2027-02-12 00:00', 'Europe/Copenhagen'),
            $recipient->token_expires_at,
        );

        $this->assertSame(InvitationStatus::Sent, $invitation->fresh()->status);
        $this->assertTrue(Event::where('type', 'invitation.sent')->exists());
        $this->assertSame(2, Event::where('type', 'invitation.recipient_sent')->count());
    }

    public function test_the_firms_footer_goes_under_the_link()
    {
        $this->user->corporation->update(['email_footer_html' => '<p><strong>Firma ApS</strong><br>CVR 12345678</p>']);
        $invitation = $this->draftWith([
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
        ]);

        $this->send($invitation)->assertOk();

        $email = $this->transport->sent[0];
        $this->assertStringContainsString('<strong>Firma ApS</strong>', $email->html);
        $this->assertGreaterThan(strpos($email->html, '/b/'), strpos($email->html, 'Firma ApS'));
        $this->assertStringContainsString('CVR 12345678', $email->text);
    }

    public function test_new_people_become_named_customers_with_their_address_and_email()
    {
        $invitation = $this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th']]);

        $this->send($invitation)->assertOk();

        $customer = Customer::findByEmail($this->user->corporation, 'ole@example.com');
        $this->assertSame('Ole Madsen', $customer->name);
        $this->assertSame('Vestergade 4, 3. th', $customer->address);

        $recipient = InvitationRecipient::sole();
        $this->assertSame($customer->id, $recipient->customer_id);
        $this->assertSame($customer->identities->sole()->id, $recipient->identity_id);
    }

    public function test_the_same_new_person_at_two_addresses_becomes_one_customer()
    {
        $invitation = $this->draftWith([
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Nørregade 9'],
        ]);

        $this->send($invitation)->assertOk();

        $this->assertSame(1, Customer::where('name', 'Ole Madsen')->count());
        $this->assertCount(2, $this->transport->sent);
    }

    public function test_somebody_who_wrote_in_unnamed_is_named_and_keeps_their_conversation()
    {
        $unnamed = Customer::factory()->for($this->user->corporation)->withEmail('ole@example.com')->create(['name' => null]);
        $conversation = $this->conversationWithAReply($unnamed);
        $invitation = $this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]);

        $this->send($invitation)->assertOk();

        $this->assertSame('Ole Madsen', $unnamed->fresh()->name);
        $this->assertSame($unnamed->id, InvitationRecipient::sole()->customer_id);
        $this->assertSame($conversation->id, $unnamed->fresh()->conversation->id);
        $this->assertSame(1, Customer::count());
    }

    public function test_the_email_lands_in_the_conversation_without_moving_it()
    {
        $customer = Customer::factory()->for($this->user->corporation)->withEmail('jens@example.com')->create(['name' => 'Jens']);
        $conversation = $this->conversationWithAReply($customer);
        $before = $conversation->only(['last_message_at', 'last_message_id', 'awaiting_since']);

        $this->send($this->draftWith([['customer_id' => $customer->id, 'address' => 'Vestergade 4']]))->assertOk();

        $recipient = InvitationRecipient::sole();
        $message = $recipient->message;
        $this->assertSame(MessageDirection::Outbound, $message->direction);
        $this->assertSame($customer->identities->sole()->id, $message->thread->identity_id);
        $this->assertSame('Inspektion af Vestergade 4', $message->thread->subject);

        $after = $conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']);
        $this->assertEquals($before, $after);
    }

    public function test_a_conversation_with_only_the_invitation_is_listed_below_real_activity()
    {
        $busy = Customer::factory()->for($this->user->corporation)->withEmail('busy@example.com')->create(['name' => 'Busy']);
        $busyConversation = $this->conversationWithAReply($busy);

        $this->send($this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]))->assertOk();

        $quiet = Customer::findByEmail($this->user->corporation, 'ole@example.com')->conversation;
        $this->assertNotNull($quiet->last_message_id);
        $this->assertNull($quiet->last_message_at);
        $this->assertNull($quiet->awaiting_since);

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $busyConversation->id)
            ->assertJsonPath('conversations.1.id', $quiet->id);
    }

    public function test_the_timeline_marks_the_message_as_the_invitation()
    {
        $this->send($this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]))->assertOk();

        $conversation = Customer::findByEmail($this->user->corporation, 'ole@example.com')->conversation;

        $this->actingAs($this->user)->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.messages.0.invitation.title', 'Inspektion, Vestergade 4');
    }

    public function test_a_failed_send_is_marked_on_the_recipient_and_the_others_still_go()
    {
        $this->transport->failFor = ['ole@example.com'];
        $invitation = $this->draftWith([
            ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ['email' => 'eva@example.com', 'name' => 'Eva Lund', 'address' => 'Vestergade 4, 1. tv'],
        ]);

        $this->send($invitation)->assertOk();

        $ole = InvitationRecipient::where('email', 'ole@example.com')->sole();
        $this->assertSame(InvitationRecipientStatus::Failed, $ole->status);
        $this->assertNotNull($ole->failure);
        $this->assertNull($ole->message_id);

        $this->assertSame(InvitationRecipientStatus::Sent, InvitationRecipient::where('email', 'eva@example.com')->sole()->status);
        $this->assertTrue(Event::where('type', 'invitation.recipient_failed')->exists());

        $this->actingAs($this->user)->getJson('/api/invitations?status=sent')
            ->assertJsonPath('invitations.0.failed_count', 1);
    }

    public function test_a_bounce_marks_the_recipient_failed_with_the_reason()
    {
        config([
            'inbox.email.mailgun.webhook_signing_key' => 'whsec-test',
            'inbox.email.webhook_token' => 'path-secret',
        ]);
        $this->send($this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]))->assertOk();
        $recipient = InvitationRecipient::sole();
        $timestamp = (string) now()->getTimestamp();

        $this->withoutHeader('Origin')->postJson('/api/webhooks/mailgun/path-secret/events', [
            'signature' => [
                'timestamp' => $timestamp,
                'token' => 'mailgun-token',
                'signature' => hash_hmac('sha256', $timestamp.'mailgun-token', 'whsec-test'),
            ],
            'event-data' => [
                'event' => 'failed',
                'severity' => 'permanent',
                'recipient' => 'ole@example.com',
                'message' => ['headers' => ['message-id' => $recipient->message->channel_data['message_id']]],
                'delivery-status' => ['code' => 550, 'description' => '550 5.1.1 User unknown'],
            ],
        ])->assertNoContent();

        $recipient->refresh();
        $this->assertSame(InvitationRecipientStatus::Failed, $recipient->status);
        $this->assertSame('550 5.1.1 User unknown', $recipient->failure);
        $this->assertTrue(Event::where('type', 'invitation.recipient_failed')->where('subject_id', $recipient->id)->exists());

        // The line is in Ole's conversation too.
        $this->assertSame(1, $recipient->customer->conversation->messages()->whereNull('channel')
            ->get()->filter(fn ($line) => ($line->channel_data['source'] ?? null) === 'delivery_failure')->count());
    }

    public function test_sending_is_refused_without_recipients()
    {
        $this->send($this->draftWith([]))->assertUnprocessable()->assertJsonValidationErrors('recipients');
    }

    public function test_sending_is_refused_while_a_recipient_lacks_an_address()
    {
        $customer = Customer::factory()->for($this->user->corporation)->withEmail('jens@example.com')->create(['name' => 'Jens']);

        $this->assertRefused($this->draftWith([['customer_id' => $customer->id, 'address' => null]]), 'recipients');
    }

    public function test_sending_is_refused_while_a_customer_has_no_email()
    {
        $customer = Customer::factory()->for($this->user->corporation)->create(['name' => 'Uden mail']);

        $this->assertRefused($this->draftWith([['customer_id' => $customer->id, 'address' => 'Vestergade 4']]), 'recipients');
    }

    public function test_sending_is_refused_when_the_text_uses_deadline_without_one()
    {
        $invitation = $this->draftWith(
            [['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']],
            body: '<p>Svar senest {deadline}</p><p>{link}</p>',
        );

        $this->assertRefused($invitation, 'body_html');
    }

    public function test_sending_is_refused_when_the_firm_has_no_email_address()
    {
        $this->user->corporation->addresses()->delete();
        $invitation = $this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]);

        $this->send($invitation)
            ->assertUnprocessable()
            ->assertJsonPath('errors.invitation.0', __('invitations.no_email_address'));
    }

    public function test_a_sent_invitation_is_not_sent_again_and_can_no_longer_be_edited()
    {
        $invitation = $this->draftWith([['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']]);
        $this->send($invitation)->assertOk();

        $this->send($invitation)->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->actingAs($this->user)->deleteJson("/api/invitations/{$invitation->id}")->assertUnprocessable();

        $this->assertCount(1, $this->transport->sent);
    }

    public function test_the_preview_warns_about_a_customer_without_an_email()
    {
        $customer = Customer::factory()->for($this->user->corporation)->create(['name' => 'Uden mail']);

        $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->payload([
            'recipients' => [['customer_id' => $customer->id, 'address' => 'Vestergade 4']],
        ]))
            ->assertOk()
            ->assertJsonFragment(['code' => 'missing_emails', 'count' => 1]);
    }

    public function test_another_firms_invitation_cannot_be_sent()
    {
        $other = Invitation::factory()->create();

        $this->send($other)->assertNotFound();
        $this->assertSame(InvitationStatus::Draft, $other->fresh()->status);
    }

    private function assertRefused(Invitation $invitation, string $field): void
    {
        $customers = Customer::count();

        $this->send($invitation)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(InvitationStatus::Draft, $invitation->fresh()->status);
        $this->assertSame($customers, Customer::count());
        $this->assertSame([], $this->transport->sent);
    }

    private function send(Invitation $invitation)
    {
        return $this->actingAs($this->user)->postJson("/api/invitations/{$invitation->id}/send");
    }

    /**
     * @param  list<array<string, mixed>>  $recipients
     */
    private function draftWith(array $recipients, ?string $deadline = null, ?string $body = null): Invitation
    {
        $id = $this->actingAs($this->user)->postJson('/api/invitations', $this->payload([
            'recipients' => $recipients,
            'deadline' => $deadline,
            ...($body === null ? [] : ['body_html' => $body]),
        ]))->assertCreated()->json('invitation.id');

        return Invitation::findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Inspektion, Vestergade 4',
            'subject' => 'Inspektion af {adresse}',
            'body_html' => '<p>Kære {navn}</p><p>{link}</p>',
            'deadline' => null,
            'schedule' => [
                'visit_minutes' => 60,
                'gap_minutes' => 0,
                'rounding_minutes' => 60,
                'notice_hours' => 24,
                'staff_ids' => [$this->mads->id],
                'days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']],
                'breaks' => [],
            ],
            'recipients' => [],
        ], $overrides);
    }

    /**
     * A conversation the customer has been writing in and is waiting on us.
     */
    private function conversationWithAReply(Customer $customer): Conversation
    {
        $identity = $customer->identities()->where('address_type', AddressType::Email)->sole();
        $thread = $identity->threads()->create([
            'corporation_id' => $customer->corporation_id,
            'external_key' => 'earlier',
            'subject' => 'Utæt radiator',
        ]);
        $sentAt = CarbonImmutable::now()->subDay();
        $message = $thread->messages()->create([
            'corporation_id' => $customer->corporation_id,
            'channel' => 'email',
            'direction' => MessageDirection::Inbound,
            'body' => 'Radiatoren drypper',
            'sent_at' => $sentAt,
        ]);

        return $customer->corporation->conversations()->create([
            'customer_id' => $customer->id,
            'status' => ConversationStatus::Open,
            'last_message_at' => $sentAt,
            'last_message_id' => $message->id,
            'awaiting_since' => $sentAt,
        ]);
    }
}
