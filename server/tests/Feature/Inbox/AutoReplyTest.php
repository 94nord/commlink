<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\EmailChannelAdapter;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An out-of-office is in the timeline, but it is not the customer writing:
 * it does not move the conversation, start an Afventer clock, reopen an
 * archived one or count as unread (docs/product.md → "First customer and
 * launch scope").
 */
class AutoReplyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Corporation $corporation;

    private Identity $identity;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->create();
        $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'booking@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $this->user = User::factory()->for($this->corporation)->create();

        $customer = Customer::factory()->for($this->corporation)->create(['name' => 'Anna']);
        $this->identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'address_type' => AddressType::Email,
            'value' => 'anna@example.com',
        ]);
        $this->conversation = Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'status' => ConversationStatus::Open,
        ]);

        // The firm wrote last and is owed nothing.
        $thread = Thread::factory()->create([
            'corporation_id' => $this->corporation->id,
            'identity_id' => $this->identity->id,
            'subject' => 'Inspektion',
        ]);
        $answer = Message::factory()->create([
            'corporation_id' => $this->corporation->id,
            'thread_id' => $thread->id,
            'channel' => Channel::Email,
            'direction' => MessageDirection::Outbound,
            'user_id' => $this->user->id,
            'body' => 'Passer tirsdag?',
            'sent_at' => CarbonImmutable::now()->subDay(),
        ]);
        $this->conversation->touchLastMessage($answer);
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function headers(): array
    {
        return [
            'Auto-Submitted: auto-replied' => [['Auto-Submitted' => 'auto-replied'], true],
            'Auto-Submitted with parameters' => [['auto-submitted' => 'auto-replied; owner-email="anna@example.com"'], true],
            'Auto-Submitted: auto-generated' => [['Auto-Submitted' => 'auto-generated'], true],
            'Auto-Submitted: no' => [['Auto-Submitted' => 'no'], false],
            'X-Autoreply: yes' => [['X-Autoreply' => 'yes'], true],
            'Precedence: auto_reply' => [['Precedence' => 'auto_reply'], true],
            'Precedence: bulk is a newsletter, not a reply' => [['Precedence' => 'bulk'], false],
            'no headers' => [[], false],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('headers')]
    public function test_it_is_told_by_the_headers_a_mail_server_sets(array $headers, bool $automatic)
    {
        $this->assertSame($automatic, EmailChannelAdapter::isAutomatic($headers));
    }

    public function test_an_out_of_office_lands_in_the_timeline_marked()
    {
        $this->receive('Jeg er på ferie til den 4. januar.', ['Auto-Submitted' => 'auto-replied']);

        $message = Message::query()->where('direction', MessageDirection::Inbound)->sole();
        $this->assertTrue($message->automatic);

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.messages.1.body', 'Jeg er på ferie til den 4. januar.')
            ->assertJsonPath('conversation.messages.1.automatic', true);
    }

    public function test_an_out_of_office_does_not_move_the_conversation_or_start_the_clock()
    {
        $before = $this->conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']);

        $this->receive('Jeg er på ferie.', ['Auto-Submitted' => 'auto-replied']);

        $this->assertEquals($before, $this->conversation->fresh()->only(['last_message_at', 'last_message_id', 'awaiting_since']));
        $this->assertNull($this->conversation->fresh()->awaiting_since);
    }

    public function test_an_out_of_office_does_not_count_as_unread()
    {
        $this->receive('Jeg er på ferie.', ['X-Autoreply' => 'yes']);

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.unreadCount', 0);
    }

    public function test_an_out_of_office_does_not_reopen_an_archived_conversation()
    {
        $this->conversation->update(['status' => ConversationStatus::Archived]);

        $this->receive('Jeg er på ferie.', ['Auto-Submitted' => 'auto-replied']);

        $this->assertSame(ConversationStatus::Archived, $this->conversation->fresh()->status);
        $this->assertDatabaseMissing('events', ['type' => 'conversation.reopened']);
    }

    public function test_the_customer_writing_afterwards_counts_as_usual()
    {
        $this->receive('Jeg er på ferie.', ['Auto-Submitted' => 'auto-replied']);
        $this->receive('Tirsdag passer fint.');

        $real = Message::query()->where('body', 'Tirsdag passer fint.')->sole();
        $conversation = $this->conversation->fresh();

        $this->assertSame($real->id, $conversation->last_message_id);
        $this->assertNotNull($conversation->awaiting_since);

        $this->actingAs($this->user)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.unreadCount', 1);
    }

    public function test_recomputing_the_clock_ignores_an_out_of_office_too()
    {
        $this->receive('Jeg er på ferie.', ['Auto-Submitted' => 'auto-replied']);

        $this->conversation->fresh()->recomputeLastMessage();

        $this->assertNull($this->conversation->fresh()->awaiting_since);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function receive(string $text, array $headers = []): void
    {
        $adapter = app(ChannelRegistry::class)->for(Channel::Email);

        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive([
            'from' => 'Anna <anna@example.com>',
            'to' => 'booking@firma.dk',
            'subject' => 'SV: Inspektion',
            'text' => $text,
            'message_id' => bin2hex(random_bytes(8)).'@example.com',
            'headers' => $headers,
        ]));
    }
}
