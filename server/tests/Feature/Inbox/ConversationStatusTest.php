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
 * The two things a conversation is, kept apart on purpose.
 *
 * `status` is a decision somebody made — is this in the working queue at all.
 * `awaiting_since` is what the timeline says: does the firm owe this person a
 * reply, and since when. Neither is the other, and the failure the pair exists
 * to prevent is a conversation three people have read and nobody has answered.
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

    public function test_an_inbound_message_starts_the_awaiting_clock()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 2);

        $this->assertNotNull($conversation->fresh()->awaiting_since);
    }

    public function test_the_clock_runs_from_the_first_unanswered_message()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 5);
        $first = $conversation->fresh()->awaiting_since;

        $this->messageOn($conversation->customer->identities->first(), 'Er I der?', hoursAgo: 1);

        // Somebody who writes twice has been waiting since the first time,
        // not the second.
        $this->assertTrue($first->equalTo($conversation->fresh()->awaiting_since));
    }

    public function test_a_reply_from_a_person_stops_the_clock()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 3);

        $this->messageOn(
            $conversation->customer->identities->first(),
            'Vi kommer i morgen',
            hoursAgo: 1,
            author: $this->user,
        );

        $this->assertNull($conversation->fresh()->awaiting_since);
    }

    public function test_an_outbound_nobody_wrote_does_not_stop_the_clock()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 3);
        $started = $conversation->fresh()->awaiting_since;

        // An automated acknowledgement has no author. Letting it count as an
        // answer is how a fresh lead would go quiet the moment the firm's own
        // robot replied to it.
        $this->messageOn(
            $conversation->customer->identities->first(),
            'Tak for din henvendelse',
            hoursAgo: 2,
            outboundWithoutAuthor: true,
        );

        $this->assertTrue($started->equalTo($conversation->fresh()->awaiting_since));
    }

    public function test_the_awaiting_queue_is_oldest_first_and_skips_answered_conversations()
    {
        $waitedLonger = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 6);
        $waitedLess = $this->conversationWith('+4520000002', 'Hej', hoursAgo: 2);

        $answered = $this->conversationWith('+4520000003', 'Hej', hoursAgo: 4);
        $this->messageOn($answered->customer->identities->first(), 'Svar', hoursAgo: 1, author: $this->user);

        $response = $this->actingAs($this->user)->getJson('/api/conversations?awaiting=us')->assertOk();

        // Whoever has waited longest is the one about to give up, so they are
        // at the top — the reverse of every other view.
        $response->assertJsonCount(2, 'conversations');
        $response->assertJsonPath('conversations.0.id', $waitedLonger->id);
        $response->assertJsonPath('conversations.1.id', $waitedLess->id);
    }

    public function test_archiving_leaves_the_awaiting_clock_alone()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 4);
        $started = $conversation->fresh()->awaiting_since;

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}", ['status' => 'archived'])
            ->assertOk();

        // A conversation leaves the queue by changing status, not by the firm
        // declaring itself caught up. Reopened next month, it still says the
        // customer has been waiting since today.
        $this->assertTrue($started->equalTo($conversation->fresh()->awaiting_since));
    }

    public function test_recomputing_the_clock_agrees_with_the_running_one()
    {
        $conversation = $this->conversationWith('+4520000001', 'Hej', hoursAgo: 6);
        $identity = $conversation->customer->identities->first();

        $this->messageOn($identity, 'Svar', hoursAgo: 5, author: $this->user);
        $this->messageOn($identity, 'Endnu et spørgsmål', hoursAgo: 4);
        $this->messageOn($identity, 'Tak for din henvendelse', hoursAgo: 3, outboundWithoutAuthor: true);
        $this->messageOn($identity, 'Hallo?', hoursAgo: 2);

        $running = $conversation->fresh()->awaiting_since;

        // The cheap incremental rule and the full walk of the timeline must
        // never disagree, or a merge would silently move the clock.
        $conversation->fresh()->recomputeLastMessage();

        $this->assertTrue($running->equalTo($conversation->fresh()->awaiting_since));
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

    private function receiveSms(string $from, string $body): void
    {
        $adapter = app(ChannelRegistry::class)->for(Channel::Sms);

        app(IngestInboundMessage::class)->handle(
            $this->corporation,
            $adapter,
            $adapter->receive(['from' => $from, 'to' => '+4533221100', 'body' => $body]),
        );
    }

    private function conversationWith(string $address, string $body, int $hoursAgo = 1): Conversation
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

        $this->messageOn($identity, $body, $hoursAgo);

        return $conversation->fresh();
    }

    private function messageOn(
        Identity $identity,
        string $body,
        int $hoursAgo = 1,
        ?User $author = null,
        bool $outboundWithoutAuthor = false,
    ): Message {
        $thread = $identity->threads()->first() ?? Thread::factory()->create([
            'corporation_id' => $identity->corporation_id,
            'identity_id' => $identity->id,
        ]);

        $outbound = $author !== null || $outboundWithoutAuthor;

        $message = Message::factory()->create([
            'corporation_id' => $identity->corporation_id,
            'thread_id' => $thread->id,
            'direction' => $outbound ? MessageDirection::Outbound : MessageDirection::Inbound,
            'user_id' => $author?->id,
            'body' => $body,
            'sent_at' => now()->subHours($hoursAgo),
        ]);

        $identity->customer->conversation?->touchLastMessage($message);

        return $message;
    }
}
