<?php

namespace Tests\Feature\CaseFiles;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\MessageDirection;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Sms\SmsChannelAdapter;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sag on a message (docs/cases-plan.md, slice 3): set when sending,
 * inherited by an email reply, never guessed for SMS, changeable later.
 */
class CaseFileMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    private User $user;

    private Customer $customer;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->texting('+4533221100')->create();
        $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'booking@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $this->user = User::factory()->for($this->corporation)->create();
        $this->customer = Customer::factory()->for($this->corporation)->create(['name' => 'Anna']);
        $this->conversation = Conversation::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $this->customer->id,
        ]);
    }

    public function test_a_reply_sent_about_a_sag_carries_it_into_the_timeline()
    {
        $thread = $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create(['title' => 'Vandskade', 'reference' => '1042']);

        $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/messages", [
            'body' => 'Vi kommer tirsdag',
            'threadId' => $thread->id,
            'caseFileId' => $caseFile->id,
        ])->assertCreated()->assertJsonPath('message.caseFile.reference', '1042');

        $this->assertSame($caseFile->id, Message::sole()->case_file_id);

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertJsonPath('conversation.messages.0.caseFile.title', 'Vandskade')
            ->assertJsonPath('conversation.openCaseFiles.0.id', $caseFile->id);
    }

    public function test_a_first_message_to_a_customer_can_be_about_a_sag()
    {
        $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create();

        $this->actingAs($this->user)->postJson('/api/conversations', [
            'customerId' => $this->customer->id,
            'body' => 'Vi har modtaget jeres sag',
            'caseFileId' => $caseFile->id,
        ])->assertCreated();

        $this->assertSame($caseFile->id, Message::sole()->case_file_id);
    }

    public function test_a_first_message_cannot_name_another_customers_sag()
    {
        $this->smsThread();
        $foreign = CaseFile::factory()->for(Customer::factory()->for($this->corporation))->create();

        $this->actingAs($this->user)->postJson('/api/conversations', [
            'customerId' => $this->customer->id,
            'body' => 'Hej',
            'caseFileId' => $foreign->id,
        ])->assertJsonValidationErrors('caseFileId');
    }

    public function test_a_sag_of_another_customer_is_refused()
    {
        $thread = $this->smsThread();
        $foreign = CaseFile::factory()->for(Customer::factory()->for($this->corporation))->create();

        $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/messages", [
            'body' => 'Hej',
            'threadId' => $thread->id,
            'caseFileId' => $foreign->id,
        ])->assertJsonValidationErrors('caseFileId');

        $this->assertSame(0, Message::count());
    }

    public function test_only_open_sager_are_offered_to_the_composer()
    {
        CaseFile::factory()->for($this->customer)->create(['title' => 'Open one']);
        CaseFile::factory()->for($this->customer)->closed()->create(['title' => 'Closed one']);

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertJsonCount(1, 'conversation.openCaseFiles')
            ->assertJsonPath('conversation.openCaseFiles.0.title', 'Open one');
    }

    public function test_an_email_reply_inherits_the_sag_of_what_the_firm_last_sent_in_its_thread()
    {
        $caseFile = CaseFile::factory()->for($this->customer)->create();
        $thread = $this->emailThread('Inspektion');
        $this->outbound($thread, Channel::Email, $caseFile);

        $this->receiveEmail('SV: Inspektion', 'Tirsdag passer fint');

        $reply = Message::query()->where('direction', MessageDirection::Inbound)->sole();
        $this->assertSame($thread->id, $reply->thread_id);
        $this->assertSame($caseFile->id, $reply->case_file_id);
    }

    public function test_an_email_reply_to_a_message_without_a_sag_gets_none()
    {
        $thread = $this->emailThread('Spørgsmål');
        $this->outbound($thread, Channel::Email, null);

        $this->receiveEmail('SV: Spørgsmål', 'Svar');

        $this->assertNull(Message::query()->where('direction', MessageDirection::Inbound)->sole()->case_file_id);
    }

    public function test_an_sms_is_never_given_a_sag_by_guessing()
    {
        $caseFile = CaseFile::factory()->for($this->customer)->create();
        $thread = $this->smsThread();
        $this->outbound($thread, Channel::Sms, $caseFile);

        $adapter = app(SmsChannelAdapter::class);
        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => 'Fint',
            'provider_id' => 'SM1',
            'media' => [],
        ]));

        $this->assertNull(Message::query()->where('direction', MessageDirection::Inbound)->sole()->case_file_id);
    }

    public function test_a_messages_sag_can_be_changed_and_cleared()
    {
        $thread = $this->smsThread();
        $first = CaseFile::factory()->for($this->customer)->create();
        $second = CaseFile::factory()->for($this->customer)->create();
        $message = $this->outbound($thread, Channel::Sms, $first);

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/messages/{$message->id}", ['caseFileId' => $second->id])
            ->assertOk()
            ->assertJsonPath('caseFile.id', $second->id);
        $this->assertSame($second->id, $message->fresh()->case_file_id);
        $this->assertSame($thread->id, $message->fresh()->thread_id);

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/messages/{$message->id}", ['caseFileId' => null])
            ->assertOk()
            ->assertJsonPath('caseFile', null);
        $this->assertNull($message->fresh()->case_file_id);

        $this->assertSame(2, Event::where('type', 'message.case_linked')->count());
    }

    public function test_a_message_of_another_conversation_cannot_be_relinked()
    {
        $other = Customer::factory()->for($this->corporation)->create();
        $otherIdentity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $other->id,
            'value' => '+4520000009',
        ]);
        $otherThread = Thread::factory()->create(['corporation_id' => $this->corporation->id, 'identity_id' => $otherIdentity->id]);
        $message = $this->outbound($otherThread, Channel::Sms, null);
        $this->smsThread();

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/messages/{$message->id}", ['caseFileId' => null])
            ->assertNotFound();
    }

    public function test_the_sag_lists_its_threads_and_cannot_be_deleted_once_it_has_messages()
    {
        $thread = $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create();
        $this->outbound($thread, Channel::Sms, $caseFile, 'Om sagen');
        $this->outbound($thread, Channel::Sms, null, 'Ikke om sagen');

        $this->actingAs($this->user)->getJson("/api/cases/{$caseFile->id}/messages")
            ->assertOk()
            ->assertJsonPath('conversationId', $this->conversation->id)
            ->assertJsonPath('summary.messages', 1)
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('threads.0.id', $thread->id)
            ->assertJsonPath('threads.0.messageCount', 1)
            ->assertJsonPath('threads.0.threadMessageCount', 2)
            ->assertJsonPath('threads.0.linked', false)
            ->assertJsonPath('threads.0.last.body', 'Om sagen')
            ->assertJsonPath('threads.0.awaiting', 'customer')
            ->assertJsonPath('threads.0.conversationId', $this->conversation->id);

        $this->actingAs($this->user)->deleteJson("/api/cases/{$caseFile->id}")->assertJsonValidationErrors('caseFile');
        $this->assertNotNull($caseFile->fresh());
    }

    public function test_a_thread_linked_to_a_sag_takes_its_messages_and_the_ones_after_along()
    {
        $thread = $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create(['title' => 'Vandskade']);
        $other = CaseFile::factory()->for($this->customer)->create();
        $plain = $this->outbound($thread, Channel::Sms, null);
        $aboutOther = $this->outbound($thread, Channel::Sms, $other);

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/threads/{$thread->id}", ['caseFileId' => $caseFile->id])
            ->assertOk()
            ->assertJsonPath('caseFile.title', 'Vandskade');

        $this->assertSame($caseFile->id, $plain->fresh()->case_file_id);
        // Sent about another sag on purpose: kept.
        $this->assertSame($other->id, $aboutOther->fresh()->case_file_id);

        // A text arriving in the thread now follows it, SMS or not.
        $adapter = app(SmsChannelAdapter::class);
        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => 'Tak',
            'provider_id' => 'SM2',
            'media' => [],
        ]));
        $this->assertSame($caseFile->id, Message::query()->where('direction', MessageDirection::Inbound)->sole()->case_file_id);

        // And so does a reply sent in it.
        $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/messages", ['body' => 'Vi kommer', 'threadId' => $thread->id])
            ->assertCreated()
            ->assertJsonPath('message.caseFile.id', $caseFile->id);

        $this->actingAs($this->user)->getJson("/api/conversations/{$this->conversation->id}")
            ->assertJsonPath('conversation.threads.0.caseFile.id', $caseFile->id);
    }

    public function test_the_sag_shows_a_thread_waiting_on_the_firm_when_the_customer_wrote_last()
    {
        $thread = $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create();
        $thread->update(['case_file_id' => $caseFile->id]);
        $this->outbound($thread, Channel::Sms, $caseFile);
        Message::factory()->create([
            'corporation_id' => $this->corporation->id,
            'thread_id' => $thread->id,
            'case_file_id' => $caseFile->id,
            'channel' => Channel::Sms,
            'direction' => MessageDirection::Inbound,
            'body' => 'Hvornår kommer I?',
            'sent_at' => now(),
        ]);

        $this->actingAs($this->user)->getJson("/api/cases/{$caseFile->id}/messages")
            ->assertJsonPath('threads.0.linked', true)
            ->assertJsonPath('threads.0.awaiting', 'us')
            ->assertJsonPath('threads.0.address', '+4520123456')
            ->assertJsonPath('summary.awaitingUs', 1);
    }

    public function test_taking_a_thread_off_its_sag_lets_its_messages_go()
    {
        $thread = $this->smsThread();
        $caseFile = CaseFile::factory()->for($this->customer)->create();
        $other = CaseFile::factory()->for($this->customer)->create();
        $thread->update(['case_file_id' => $caseFile->id]);
        $linked = $this->outbound($thread, Channel::Sms, $caseFile);
        $aboutOther = $this->outbound($thread, Channel::Sms, $other);

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/threads/{$thread->id}", ['caseFileId' => null])
            ->assertOk();

        $this->assertNull($thread->fresh()->case_file_id);
        $this->assertNull($linked->fresh()->case_file_id);
        $this->assertSame($other->id, $aboutOther->fresh()->case_file_id);
    }

    public function test_a_thread_cannot_be_linked_to_another_customers_sag()
    {
        $thread = $this->smsThread();
        $stranger = CaseFile::factory()->create();

        $this->actingAs($this->user)->patchJson("/api/conversations/{$this->conversation->id}/threads/{$thread->id}", ['caseFileId' => $stranger->id])
            ->assertJsonValidationErrors('caseFileId');

        $this->assertNull($thread->fresh()->case_file_id);
    }

    private function smsThread(): Thread
    {
        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $this->customer->id,
            'value' => '+4520123456',
        ]);

        return Thread::factory()->create(['corporation_id' => $this->corporation->id, 'identity_id' => $identity->id]);
    }

    private function emailThread(string $subject): Thread
    {
        $identity = $this->customer->identities()->firstWhere('address_type', AddressType::Email)
            ?? Identity::factory()->create([
                'corporation_id' => $this->corporation->id,
                'customer_id' => $this->customer->id,
                'address_type' => AddressType::Email,
                'value' => 'anna@example.com',
            ]);

        return Thread::factory()->create([
            'corporation_id' => $this->corporation->id,
            'identity_id' => $identity->id,
            'subject' => $subject,
        ]);
    }

    private function outbound(Thread $thread, Channel $channel, ?CaseFile $caseFile, string $body = 'Fra firmaet'): Message
    {
        return Message::factory()->create([
            'corporation_id' => $this->corporation->id,
            'thread_id' => $thread->id,
            'case_file_id' => $caseFile?->id,
            'channel' => $channel,
            'direction' => MessageDirection::Outbound,
            'user_id' => $this->user->id,
            'body' => $body,
            'sent_at' => now()->subHour(),
        ]);
    }

    private function receiveEmail(string $subject, string $text): void
    {
        $adapter = app(ChannelRegistry::class)->for(Channel::Email);

        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive([
            'from' => 'Anna <anna@example.com>',
            'to' => 'booking@firma.dk',
            'subject' => $subject,
            'text' => $text,
            'message_id' => bin2hex(random_bytes(8)).'@example.com',
            'headers' => [],
        ]));
    }
}
