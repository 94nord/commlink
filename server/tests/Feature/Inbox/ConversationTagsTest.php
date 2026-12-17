<?php

namespace Tests\Feature\Inbox;

use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Tags on the conversation itself — what is going on with a person now, as
 * against their lasting customer tags — put on as a message goes out, and
 * kept through archiving.
 */
class ConversationTagsTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    private User $user;

    private Customer $customer;

    private Conversation $conversation;

    private Thread $thread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->texting('+4533221100')->create();
        $this->user = User::factory()->for($this->corporation)->create();
        $this->customer = Customer::factory()->for($this->corporation)->create(['name' => 'Anna']);
        $this->conversation = Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $this->customer->id,
        ]);
        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $this->customer->id,
            'value' => '+4520123456',
        ]);
        $this->thread = Thread::factory()->create(['corporation_id' => $this->corporation->id, 'identity_id' => $identity->id]);
    }

    public function test_a_reply_tags_the_conversation_not_the_customer()
    {
        $tag = $this->tag('Venter på tilbud');

        $this->reply(['tagIds' => [$tag->id]])->assertCreated();
        // Sent again with the same tag: still one.
        $this->reply(['tagIds' => [$tag->id]])->assertCreated();

        $this->assertSame([$tag->id], $this->conversation->tags()->pluck('tags.id')->all());
        $this->assertCount(0, $this->customer->tags);
        $this->assertSame(1, Event::where('type', 'tag.attached')->count());

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertJsonPath('conversation.conversationTags.0.name', 'Venter på tilbud')
            ->assertJsonPath('conversation.tags', []);
    }

    public function test_a_tag_that_is_not_the_firms_or_is_archived_sends_nothing()
    {
        $foreign = Tag::factory()->create();
        $archived = Tag::factory()->for($this->corporation)->create([
            'project_id' => Project::factory()->archived()->create(['corporation_id' => $this->corporation->id])->id,
        ]);

        $this->reply(['tagIds' => [$foreign->id]])->assertJsonValidationErrors('tagIds');
        $this->reply(['tagIds' => [$archived->id]])->assertJsonValidationErrors('tagIds');

        $this->assertSame(0, Message::count());
    }

    public function test_the_inbox_filters_by_conversation_tags_and_archiving_keeps_them()
    {
        $tag = $this->tag('Venter på tilbud');
        $this->reply(['tagIds' => [$tag->id]])->assertCreated();

        $this->actingAs($this->user)->getJson("/api/conversations?tag[]={$tag->id}")
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.conversationTags.0.id', $tag->id);

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}", ['status' => 'archived'])->assertOk();

        $this->actingAs($this->user)->getJson("/api/conversations?status=archived&tag[]={$tag->id}")
            ->assertJsonCount(1, 'conversations');
    }

    public function test_a_conversation_tag_can_be_taken_off_again()
    {
        $tag = $this->tag('Venter på tilbud');
        $this->conversation->tags()->attach($tag->id);

        $this->actingAs($this->user)->postJson("/api/tags/{$tag->id}/detach", ['type' => 'conversation', 'ids' => [$this->conversation->id]])
            ->assertOk();

        $this->assertCount(0, $this->conversation->fresh()->tags);
    }

    private function reply(array $extra): TestResponse
    {
        return $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/messages", [
            'body' => 'Vi vender tilbage',
            'threadId' => $this->thread->id,
            ...$extra,
        ]);
    }

    private function tag(string $name): Tag
    {
        return Tag::factory()->for($this->corporation)->create(['name' => $name]);
    }
}
