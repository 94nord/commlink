<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\EmailMessageId;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Mailgun's delivery events: a permanent failure becomes a line in the
 * conversation, matched by the Message-ID we sent; everything else is
 * acknowledged and ignored.
 */
class MailgunEventsTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_KEY = 'whsec-test';

    private const PATH_TOKEN = 'path-secret';

    private const MESSAGE_ID = '0f6c1e9a-2d1b-4c55-9a7e-1a2b3c4d5e6f@firma.dk';

    private User $user;

    private Conversation $conversation;

    private Message $sent;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbox.email.mailgun.webhook_signing_key' => self::SIGNING_KEY,
            'inbox.email.webhook_token' => self::PATH_TOKEN,
        ]);

        $corporation = Corporation::factory()->create();
        $this->user = User::factory()->for($corporation)->create();
        $customer = Customer::factory()->for($corporation)->create(['name' => 'Anna']);
        $identity = Identity::factory()->create([
            'corporation_id' => $corporation->id,
            'customer_id' => $customer->id,
            'address_type' => AddressType::Email,
            'value' => 'anna@example.com',
        ]);
        $this->conversation = Conversation::factory()->create([
            'corporation_id' => $corporation->id,
            'customer_id' => $customer->id,
            'status' => ConversationStatus::Open,
        ]);
        $thread = Thread::factory()->create([
            'corporation_id' => $corporation->id,
            'identity_id' => $identity->id,
            'subject' => 'Inspektion',
        ]);
        $this->sent = Message::factory()->create([
            'corporation_id' => $corporation->id,
            'thread_id' => $thread->id,
            'channel' => Channel::Email,
            'direction' => MessageDirection::Outbound,
            'user_id' => $this->user->id,
            'body' => 'Passer tirsdag?',
            'channel_data' => ['from' => 'booking@firma.dk', 'to' => 'anna@example.com', 'message_id' => self::MESSAGE_ID],
            'sent_at' => CarbonImmutable::now()->subHour(),
        ]);
        EmailMessageId::create(['message_id' => self::MESSAGE_ID, 'thread_id' => $thread->id]);
        $this->conversation->touchLastMessage($this->sent);
    }

    public function test_a_hard_bounce_becomes_a_line_in_the_conversation()
    {
        $this->event()->assertNoContent();

        $line = $this->conversation->messages()->sole();

        $this->assertNull($line->channel);
        $this->assertSame(MessageDirection::Outbound, $line->direction);
        $this->assertNull($line->user_id);
        $this->assertSame('delivery_failure', $line->channel_data['source']);
        $this->assertSame($this->sent->id, $line->channel_data['failed_message_id']);
        $this->assertSame(
            'Mailen til anna@example.com kom ikke frem: 550 5.1.1 The email account that you tried to reach does not exist.',
            $line->body,
        );

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.messages.1.deliveryFailure.address', 'anna@example.com')
            ->assertJsonPath('conversation.messages.1.deliveryFailure.reason', '550 5.1.1 The email account that you tried to reach does not exist.');
    }

    public function test_the_line_does_not_move_the_conversation()
    {
        $before = $this->conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']);

        $this->event()->assertNoContent();

        $this->assertEquals($before, $this->conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']));
    }

    public function test_the_failure_goes_on_the_spine()
    {
        $this->event();

        $event = Event::where('type', 'message.delivery_failed')->sole();
        $this->assertSame($this->sent->id, $event->subject_id);
        $this->assertSame('anna@example.com', $event->payload['address']);
    }

    public function test_the_same_failure_reported_twice_is_one_line()
    {
        $this->event(token: 'first');
        $this->event(token: 'second')->assertNoContent();

        $this->assertSame(1, $this->conversation->messages()->count());
        $this->assertSame(1, Event::where('type', 'message.delivery_failed')->count());
    }

    public function test_an_address_on_mailguns_bounce_list_is_a_failure_too()
    {
        $this->event([
            'reason' => 'suppress-bounce',
            'delivery-status' => ['code' => 605, 'message' => 'Not delivering to previously bounced address', 'description' => ''],
        ])->assertNoContent();

        $this->assertStringEndsWith('Not delivering to previously bounced address', $this->conversation->messages()->sole()->body);
    }

    public function test_a_rejected_message_is_a_failure_with_mailguns_reason()
    {
        $this->event([
            'event' => 'rejected',
            'severity' => null,
            'delivery-status' => null,
            'reject' => ['reason' => 'Sandbox subdomains are for test purposes only', 'description' => ''],
        ])->assertNoContent();

        $this->assertStringEndsWith('Sandbox subdomains are for test purposes only', $this->conversation->messages()->sole()->body);
    }

    public function test_a_temporary_failure_is_left_to_mailgun_to_retry()
    {
        $this->event(['severity' => 'temporary'])->assertNoContent();

        $this->assertSame(0, $this->conversation->messages()->count());
    }

    public function test_a_delivery_is_not_news()
    {
        $this->event(['event' => 'delivered', 'severity' => null])->assertNoContent();

        $this->assertSame(0, $this->conversation->messages()->count());
        $this->assertSame(0, Event::where('type', 'message.delivery_failed')->count());
    }

    public function test_a_message_we_do_not_hold_is_acknowledged_and_ignored()
    {
        $this->event(['message' => ['headers' => ['message-id' => 'someone-else@elsewhere.example']]])->assertNoContent();

        $this->assertSame(0, $this->conversation->messages()->count());
    }

    public function test_an_unsigned_event_is_refused()
    {
        $this->event(signWith: 'key-api')->assertUnauthorized();

        $this->assertSame(0, $this->conversation->messages()->count());
    }

    public function test_the_wrong_path_token_is_a_404()
    {
        $this->event(path: 'guessed')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function event(array $data = [], string $token = 'mailgun-token', ?string $signWith = null, string $path = self::PATH_TOKEN): TestResponse
    {
        $timestamp = (string) now()->getTimestamp();

        return $this->withoutHeader('Origin')->postJson("/api/webhooks/mailgun/{$path}/events", [
            'signature' => [
                'timestamp' => $timestamp,
                'token' => $token,
                'signature' => hash_hmac('sha256', $timestamp.$token, $signWith ?? self::SIGNING_KEY),
            ],
            'event-data' => array_replace([
                'event' => 'failed',
                'severity' => 'permanent',
                'reason' => 'bounce',
                'recipient' => 'anna@example.com',
                'message' => ['headers' => ['message-id' => self::MESSAGE_ID]],
                'delivery-status' => [
                    'code' => 550,
                    'message' => '5.1.1 The email account that you tried to reach does not exist.',
                    'description' => '550 5.1.1 The email account that you tried to reach does not exist.',
                ],
            ], $data),
        ]);
    }
}
