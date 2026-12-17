<?php

namespace Tests\Feature\Broadcasts;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\ConversationStatus;
use App\Enums\Module;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\Actions\RecordDeliveryFailure;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\BroadcastRecipient;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Udsendelser (docs/cases-plan.md, slice 5). PHPUnit runs the queue inline,
 * so every recipient's job has run by the time the send request answers.
 */
class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Corporation $corporation;

    private Tag $tag;

    /** @var object{sent: list<OutboundEmail>} */
    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->admin()->create();
        $this->corporation = $this->user->corporation;
        $this->corporation->modules()->create(['module' => Module::Email]);
        $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'kontakt@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $this->tag = Tag::factory()->create(['corporation_id' => $this->corporation->id, 'name' => 'Blok 12']);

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
    }

    public function test_a_draft_freezes_everyone_carrying_the_tag_and_lists_those_without_email_as_skipped()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: true);
        $bo = $this->customer('Bo', null, tagged: true);
        $this->customer('Carl', 'carl@example.com', tagged: false);

        $response = $this->actingAs($this->user)->postJson('/api/broadcasts', ['tag_id' => $this->tag->id, 'audience' => 'customers'])
            ->assertCreated()
            ->assertJsonPath('broadcast.tagName', 'Blok 12')
            ->assertJsonCount(2, 'broadcast.recipients');

        $recipients = collect($response->json('broadcast.recipients'))->keyBy('customer.id');
        $this->assertSame('pending', $recipients[$anna->id]['status']);
        $this->assertSame('anna@example.com', $recipients[$anna->id]['address']);
        $this->assertSame('skipped', $recipients[$bo->id]['status']);

        // Tagged later: not on a list that was frozen before.
        $this->customer('Dorte', 'dorte@example.com', tagged: true);
        $this->actingAs($this->user)->getJson('/api/broadcasts/'.$response->json('broadcast.id'))
            ->assertJsonCount(2, 'broadcast.recipients');
    }

    public function test_sending_to_sager_writes_once_per_sag_and_says_who_gets_two()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $this->caseFile($anna, 'Tag', '101');
        $this->caseFile($anna, 'Facade', '102');
        $this->caseFile($anna, 'Lukket', '103', closed: true);

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['tag_id' => $this->tag->id, 'audience' => 'case_files'])
            ->assertCreated()
            ->assertJsonCount(2, 'broadcast.recipients')
            ->assertJsonPath('broadcast.doubled', ['customers' => 1, 'max' => 2])
            ->assertJsonPath('broadcast.placeholders', ['navn', 'sag', 'sagsnr', 'adresse']);
    }

    public function test_an_empty_side_points_to_the_other_one()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $this->caseFile($anna, 'Tag', '101');

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['tag_id' => $this->tag->id, 'audience' => 'customers'])
            ->assertCreated()
            ->assertJsonCount(0, 'broadcast.recipients')
            ->assertJsonPath('broadcast.otherSide', ['audience' => 'case_files', 'count' => 1]);
    }

    public function test_each_sag_gets_its_own_email_on_a_new_thread_quietly_and_linked_to_the_sag()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $conversation = Conversation::factory()->forCustomer($anna)->create(['status' => ConversationStatus::Archived]);
        $roof = $this->caseFile($anna, 'Tag', '101', address: 'Havnegade 1');
        $facade = $this->caseFile($anna, 'Facade', '102', address: 'Havnegade 1');

        $id = $this->draft('case_files', 'Om {sag} ({sagsnr})', '<p>Hej {navn}, vi kommer til {adresse}.</p>');

        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();

        $this->assertCount(2, $this->transport->sent);
        $subjects = collect($this->transport->sent)->pluck('subject')->sort()->values()->all();
        $this->assertSame(['Om Facade (102)', 'Om Tag (101)'], $subjects);
        $this->assertStringContainsString('Hej Anna, vi kommer til Havnegade 1.', $this->transport->sent[0]->html);
        // Never BCC, never threaded onto anything.
        $this->assertSame('anna@example.com', $this->transport->sent[0]->to);
        $this->assertNull($this->transport->sent[0]->inReplyTo);

        $messages = Message::query()->orderBy('id')->get();
        $this->assertCount(2, $messages);
        $this->assertNotSame($messages[0]->thread_id, $messages[1]->thread_id);
        $this->assertEqualsCanonicalizing([$roof->id, $facade->id], $messages->pluck('case_file_id')->all());

        // Quiet: still archived, not awaiting, the list order untouched.
        $conversation->refresh();
        $this->assertSame(ConversationStatus::Archived, $conversation->status);
        $this->assertNull($conversation->awaiting_since);

        $this->assertSame(2, BroadcastRecipient::where('status', 'sent')->count());
        $this->assertSame(1, Event::where('type', 'broadcast.sent')->count());
        $this->assertSame(2, Event::where('type', 'broadcast.recipient_sent')->count());

        $this->actingAs($this->user)->getJson("/api/conversations/{$conversation->id}")
            ->assertJsonPath('conversation.messages.0.broadcast.id', $id);
    }

    public function test_it_is_refused_before_anything_changes()
    {
        $this->customer('Anna', 'anna@example.com', tagged: true);

        $id = $this->draft('customers', '', '<p>Hej {sag}</p>');

        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")
            ->assertJsonValidationErrors(['subject', 'body_html']);

        $this->assertCount(0, $this->transport->sent);
        $this->assertDatabaseHas('broadcasts', ['id' => $id, 'sent_at' => null]);
    }

    public function test_it_sends_once_and_is_then_a_record()
    {
        $this->customer('Anna', 'anna@example.com', tagged: true);
        $id = $this->draft('customers', 'Nyhed', '<p>Hej {navn}</p>');

        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertJsonValidationErrors('broadcast');
        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => 'Ændret'])->assertJsonValidationErrors('broadcast');
        $this->actingAs($this->user)->deleteJson("/api/broadcasts/{$id}")->assertJsonValidationErrors('broadcast');

        $this->assertCount(1, $this->transport->sent);
    }

    public function test_a_removed_row_is_not_sent_to()
    {
        $this->customer('Anna', 'anna@example.com', tagged: true);
        $bo = $this->customer('Bo', 'bo@example.com', tagged: true);
        $id = $this->draft('customers', 'Nyhed', '<p>Hej</p>');
        $row = BroadcastRecipient::where('customer_id', $bo->id)->sole();

        $this->actingAs($this->user)->deleteJson("/api/broadcasts/{$id}/recipients/{$row->id}")
            ->assertOk()
            ->assertJsonCount(1, 'broadcast.recipients');
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();

        $this->assertSame(['anna@example.com'], collect($this->transport->sent)->pluck('to')->all());
    }

    public function test_a_reply_marks_the_recipient_replied_and_a_bounce_marks_one_failed()
    {
        $this->customer('Anna', 'anna@example.com', tagged: true);
        $this->customer('Bo', 'bo@example.com', tagged: true);
        $id = $this->draft('customers', 'Nyhed', '<p>Hej</p>');
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();

        $toAnna = collect($this->transport->sent)->firstWhere('to', 'anna@example.com');
        $adapter = app(ChannelRegistry::class)->for(Channel::Email);
        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive([
            'from' => 'Anna <anna@example.com>',
            'to' => 'kontakt@firma.dk',
            'subject' => 'SV: Nyhed',
            'text' => 'Tak!',
            'message_id' => 'reply-1@example.com',
            'in_reply_to' => '<'.$toAnna->messageId.'>',
            'headers' => [],
        ]));

        $bo = BroadcastRecipient::query()->whereHas('identity', fn ($q) => $q->where('value', 'bo@example.com'))->sole();
        app(RecordDeliveryFailure::class)->handle($bo->message, 'Mailbox does not exist');

        $this->actingAs($this->user)->getJson('/api/broadcasts')
            ->assertJsonPath('broadcasts.0.counts', ['recipients' => 2, 'sent' => 1, 'failed' => 1, 'replied' => 1]);
        $this->assertSame('Mailbox does not exist', $bo->fresh()->failure);
    }

    public function test_another_firms_broadcast_is_not_found()
    {
        $other = User::factory()->create();

        $this->customer('Anna', 'anna@example.com', tagged: true);
        $id = $this->draft('customers', 'Nyhed', '<p>Hej</p>');

        $this->actingAs($other)->getJson("/api/broadcasts/{$id}")->assertNotFound();
        $this->actingAs($other)->postJson("/api/broadcasts/{$id}/send")->assertNotFound();
        $this->actingAs($other)->postJson('/api/broadcasts', ['tag_id' => $this->tag->id, 'audience' => 'customers'])
            ->assertJsonValidationErrors('tag_id');
    }

    public function test_a_tag_in_an_archived_project_cannot_be_sent_to()
    {
        $project = Project::factory()->archived()->create(['corporation_id' => $this->corporation->id]);
        $tag = Tag::factory()->create(['corporation_id' => $this->corporation->id, 'project_id' => $project->id]);

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['tag_id' => $tag->id, 'audience' => 'customers'])
            ->assertJsonValidationErrors('tag_id');
    }

    private function draft(string $audience, string $subject, string $bodyHtml): int
    {
        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', ['tag_id' => $this->tag->id, 'audience' => $audience])
            ->assertCreated()
            ->json('broadcast.id');

        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => $subject, 'body_html' => $bodyHtml])->assertOk();

        return $id;
    }

    private function customer(string $name, ?string $email, bool $tagged): Customer
    {
        $customer = Customer::factory()->for($this->corporation)->create(['name' => $name]);

        if ($email !== null) {
            Identity::factory()->create([
                'corporation_id' => $this->corporation->id,
                'customer_id' => $customer->id,
                'address_type' => AddressType::Email,
                'value' => $email,
            ]);
        }

        if ($tagged) {
            $customer->tags()->attach($this->tag->id);
        }

        return $customer;
    }

    private function caseFile(Customer $customer, string $title, string $reference, bool $closed = false, ?string $address = null): CaseFile
    {
        $factory = CaseFile::factory()->for($customer);
        $caseFile = ($closed ? $factory->closed() : $factory)->create(['title' => $title, 'reference' => $reference, 'address' => $address]);
        $caseFile->tags()->attach($this->tag->id);

        return $caseFile;
    }
}
