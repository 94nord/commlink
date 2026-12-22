<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Open or archived: a decision somebody made, undone when the customer
 * writes again.
 */
class ConversationStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Corporation $corporation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->texting('+4533221100')->create();
        $this->user = User::factory()->for($this->corporation)->create();
    }

    public function test_archiving_takes_a_conversation_out_of_the_queue()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej');

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'archived'])
            ->assertOk()
            ->assertJsonPath('conversation.status', 'archived');

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonCount(0, 'conversations');

        $this->actingAs($this->user)->getJson('/api/conversations?status=archived')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $conversation->id);

        $this->assertDatabaseHas('events', ['type' => 'conversation.archived']);
    }

    public function test_reopening_puts_a_conversation_back_in_the_queue()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej');
        $conversation->update(['status' => ConversationStatus::Archived]);

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'open'])
            ->assertOk()
            ->assertJsonPath('conversation.status', 'open');

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $conversation->id);

        $this->assertDatabaseHas('events', ['type' => 'conversation.reopened']);
    }

    public function test_setting_the_status_it_already_has_records_nothing()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej');

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'open'])
            ->assertOk();

        $this->assertDatabaseMissing('events', ['type' => 'conversation.reopened']);
    }

    public function test_archiving_another_firms_conversation_returns_404()
    {
        $other = Corporation::factory()->texting('+4544332211')->create();
        $conversation = Conversation::factory()->create(['corporation_id' => $other->id]);

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'archived'])
            ->assertNotFound();

        $this->assertSame(ConversationStatus::Open, $conversation->fresh()->status);
    }

    public function test_archiving_without_signing_in_returns_401()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej');

        $this->patchJson("/api/conversations/{$conversation->id}", ['status' => 'archived'])
            ->assertUnauthorized();
    }

    public function test_a_status_outside_the_enum_is_refused()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej');

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'snoozed'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_an_inbound_message_reopens_an_archived_conversation()
    {
        $conversation = $this->conversationWith('+4520123456', 'Hej');
        $conversation->update(['status' => ConversationStatus::Archived]);

        $this->receiveSms('+4520123456', 'Er I der stadig?');

        // The same conversation, never a second one — the history the firm
        // archived is the history it gets back.
        $this->assertSame(1, Conversation::query()->count());
        $this->assertSame(ConversationStatus::Open, $conversation->fresh()->status);
        $this->assertDatabaseHas('events', ['type' => 'conversation.reopened']);
    }

    public function test_an_inbound_message_to_a_live_conversation_records_no_reopen()
    {
        $this->conversationWith('+4520123456', 'Hej');

        $this->receiveSms('+4520123456', 'Og en ting til');

        $this->assertDatabaseMissing('events', ['type' => 'conversation.reopened']);
    }

    public function test_a_customer_still_cannot_hold_two_live_conversations()
    {
        // The partial unique index carries this invariant, and a migration
        // that alters `conversations` can make SQLite rebuild the table and
        // drop the index's WHERE clause without saying so.
        $customer = Customer::factory()->for($this->corporation)->unnamed()->create();

        Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
        ]);

        $this->expectException(QueryException::class);

        Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
        ]);
    }

    public function test_a_deleted_conversation_does_not_hold_its_customer()
    {
        // The other half of the same index: without its WHERE clause it would
        // count deleted rows, and a merged-away conversation would block a
        // new one forever.
        $customer = Customer::factory()->for($this->corporation)->unnamed()->create();
        $attributes = ['corporation_id' => $this->corporation->id, 'customer_id' => $customer->id];

        Conversation::factory()->create($attributes)->delete();
        $live = Conversation::factory()->create($attributes);

        $this->assertModelExists($live);
    }

    private function receiveSms(string $from, string $body): void
    {
        $adapter = app(ChannelRegistry::class)->for(Channel::Sms);

        app(IngestInboundMessage::class)->handle(
            $this->corporation,
            $adapter,
            $adapter->receive(['from' => $from, 'to' => '+4533221100', 'body' => $body]),
        );
    }

    private function conversationWith(string $address, string $body): Conversation
    {
        $customer = Customer::factory()->for($this->corporation)->unnamed()->create();

        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'address_type' => AddressType::Phone,
            'value' => $address,
        ]);

        $conversation = Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'status' => ConversationStatus::Open,
        ]);

        $this->messageOn($identity, $body);

        return $conversation->fresh();
    }

    private function messageOn(Identity $identity, string $body): Message
    {
        $thread = $identity->threads()->first() ?? Thread::factory()->create([
            'corporation_id' => $identity->corporation_id,
            'identity_id' => $identity->id,
        ]);

        $message = Message::factory()->create([
            'corporation_id' => $identity->corporation_id,
            'thread_id' => $thread->id,
            'direction' => MessageDirection::Inbound,
            'body' => $body,
            'sent_at' => now()->subHour(),
        ]);

        $identity->customer->conversation?->touchLastMessage($message);

        return $message;
    }
}
