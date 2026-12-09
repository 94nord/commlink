<?php

namespace Tests\Feature\Inbox;

use App\Inbox\ChannelRegistry;
use App\Inbox\Sms\OutboundSms;
use App\Inbox\Sms\Transport\SmsTransport;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationNoteTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Corporation $corporation;

    /** @var object{sent: list<array{0: string, 1: string, 2: string}>} */
    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->texting('+4533221100')->create();
        $this->user = User::factory()->for($this->corporation)->create();

        // A note must never go anywhere near a channel adapter — this fake
        // transport is how the tests below prove it didn't.
        $this->transport = new class implements SmsTransport
        {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $sent = [];

            public function send(OutboundSms $sms): ?string
            {
                $this->sent[] = [$sms->from, $sms->to, $sms->body];

                return 'SMfake';
            }
        };

        $this->app->instance(SmsTransport::class, $this->transport);
        $this->app->forgetInstance(ChannelRegistry::class);
    }

    public function test_a_note_can_be_added_to_a_conversation()
    {
        $conversation = $this->conversation();

        $this->actingAs($this->user)
            ->postJson("/api/conversations/{$conversation->id}/notes", ['body' => 'Called about billing, follow up Friday'])
            ->assertCreated()
            ->assertJsonPath('note.body', 'Called about billing, follow up Friday')
            ->assertJsonPath('note.author.name', $this->user->name);

        $this->assertSame([], $this->transport->sent);
        $this->assertNotNull(Event::where('type', 'note.created')->first());
        $this->assertSame(1, $conversation->notes()->count());
    }

    public function test_a_rich_note_is_sanitized_and_its_plain_body_derived_from_the_html()
    {
        $conversation = $this->conversation();

        $this->actingAs($this->user)
            ->postJson("/api/conversations/{$conversation->id}/notes", [
                'body' => 'ignored — the server derives this from bodyHtml',
                'bodyHtml' => '<p><strong>Bold</strong> text<script>alert(1)</script></p>',
            ])
            ->assertCreated()
            ->assertJsonPath('note.body', 'Bold text')
            ->assertJsonPath('note.bodyHtml', '<p><strong>Bold</strong> text</p>');
    }

    public function test_a_note_requires_a_body()
    {
        $conversation = $this->conversation();

        $this->actingAs($this->user)
            ->postJson("/api/conversations/{$conversation->id}/notes", ['body' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');
    }

    public function test_a_note_cannot_be_added_to_another_corporations_conversation()
    {
        $conversation = $this->conversation();
        $outsider = User::factory()->for(Corporation::factory()->texting('+4533229900')->create())->create();

        $this->actingAs($outsider)
            ->postJson("/api/conversations/{$conversation->id}/notes", ['body' => 'Should not land'])
            ->assertNotFound();
    }

    public function test_any_staff_member_can_edit_another_ones_note()
    {
        $conversation = $this->conversation();
        $author = User::factory()->for($this->corporation)->create();
        $note = ConversationNote::factory()->create([
            'corporation_id' => $this->corporation->id,
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
            'body' => 'Original text',
        ]);

        $this->actingAs($this->user)
            ->patchJson("/api/conversations/{$conversation->id}/notes/{$note->id}", ['body' => 'Corrected text'])
            ->assertOk()
            ->assertJsonPath('note.body', 'Corrected text');

        $this->assertSame('Corrected text', $note->fresh()->body);
        $this->assertNotNull(Event::where('type', 'note.updated')->first());
    }

    public function test_any_staff_member_can_delete_another_ones_note()
    {
        $conversation = $this->conversation();
        $author = User::factory()->for($this->corporation)->create();
        $note = ConversationNote::factory()->create([
            'corporation_id' => $this->corporation->id,
            'conversation_id' => $conversation->id,
            'user_id' => $author->id,
        ]);

        $this->actingAs($this->user)
            ->deleteJson("/api/conversations/{$conversation->id}/notes/{$note->id}")
            ->assertNoContent();

        $this->assertNull(ConversationNote::find($note->id));
        $this->assertNotNull(Event::where('type', 'note.deleted')->first());
    }

    public function test_notes_are_included_in_the_conversation_response()
    {
        $conversation = $this->conversation();
        ConversationNote::factory()->create([
            'corporation_id' => $this->corporation->id,
            'conversation_id' => $conversation->id,
            'user_id' => $this->user->id,
            'body' => 'A note',
        ]);

        $this->actingAs($this->user)
            ->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.notes.0.body', 'A note');
    }

    private function conversation(): Conversation
    {
        $customer = Customer::factory()->for($this->corporation)->unnamed()->create();

        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'value' => '+4520000001',
        ]);

        Thread::factory()->create([
            'corporation_id' => $identity->corporation_id,
            'identity_id' => $identity->id,
        ]);

        return Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
        ]);
    }
}
