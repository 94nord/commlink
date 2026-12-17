<?php

namespace Tests\Feature\Inbox;

use App\Enums\MessageDirection;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Tag;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The inbox's built-in views in the sidebar, and the chips on its rows
 * (docs/cases-plan.md, slice 4).
 */
class ConversationViewsTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->create();
        $this->user = User::factory()->for($this->corporation)->create();
    }

    public function test_the_sidebar_counts_what_awaits_us_and_what_is_open()
    {
        $this->conversation(awaiting: true);
        $this->conversation(awaiting: true);
        $this->conversation(awaiting: false);
        $this->conversation(awaiting: true, archived: true);
        // Nothing said yet: not an inbox item, so not counted.
        Conversation::factory()->create(['corporation_id' => $this->corporation->id]);
        // Another firm's.
        Conversation::factory()->create(['awaiting_since' => now()]);

        $this->actingAs($this->user)->getJson('/api/conversations/counts')
            ->assertOk()
            ->assertExactJson(['awaiting' => 2, 'open' => 3, 'views' => []]);
    }

    public function test_a_row_carries_the_persons_tags_and_the_sag_of_its_last_message()
    {
        $conversation = $this->conversation(awaiting: true);
        $customer = $conversation->customer;
        $tag = Tag::factory()->create(['corporation_id' => $this->corporation->id, 'name' => 'VIP']);
        $customer->tags()->attach($tag->id);
        $caseFile = CaseFile::factory()->for($customer)->create(['title' => 'Vandskade', 'reference' => '1042']);
        $conversation->lastMessage->update(['case_file_id' => $caseFile->id]);

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.tags.0.name', 'VIP')
            ->assertJsonPath('conversations.0.lastMessage.caseFile.reference', '1042');
    }

    private function conversation(bool $awaiting, bool $archived = false): Conversation
    {
        $customer = Customer::factory()->for($this->corporation)->create();
        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'value' => '+452012'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
        ]);
        $thread = Thread::factory()->create(['corporation_id' => $this->corporation->id, 'identity_id' => $identity->id]);
        $message = Message::factory()->create([
            'corporation_id' => $this->corporation->id,
            'thread_id' => $thread->id,
            'direction' => MessageDirection::Inbound,
            'sent_at' => now()->subHour(),
        ]);

        return Conversation::factory()->forCustomer($customer)->create([
            'status' => $archived ? 'archived' : 'open',
            'last_message_id' => $message->id,
            'last_message_at' => $message->sent_at,
            'awaiting_since' => $awaiting ? $message->sent_at : null,
        ]);
    }
}
