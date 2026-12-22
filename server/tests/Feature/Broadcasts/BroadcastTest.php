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
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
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

    public function test_a_draft_freezes_the_picked_customers_and_lists_those_without_email_as_skipped()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $bo = $this->customer('Bo', null, tagged: false);
        $this->customer('Carl', 'carl@example.com', tagged: false);

        $response = $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id, $bo->id]])
            ->assertCreated()
            ->assertJsonPath('broadcast.tagName', null)
            // Nobody is about a sag, so there is nothing to fill those from.
            ->assertJsonPath('broadcast.placeholders', ['navn'])
            ->assertJsonCount(2, 'broadcast.recipients');

        $recipients = collect($response->json('broadcast.recipients'))->keyBy('customer.id');
        $this->assertSame('pending', $recipients[$anna->id]['status']);
        $this->assertSame('anna@example.com', $recipients[$anna->id]['address']);
        $this->assertSame('skipped', $recipients[$bo->id]['status']);

        // An address added later does not change a list frozen before.
        Identity::factory()->create(['corporation_id' => $this->corporation->id, 'customer_id' => $bo->id, 'address_type' => AddressType::Email, 'value' => 'bo@example.com']);
        $this->actingAs($this->user)->getJson('/api/broadcasts/'.$response->json('broadcast.id'))
            ->assertJsonPath('broadcast.recipients.1.status', 'skipped');
    }

    public function test_a_preview_lists_who_would_get_it_and_saves_nothing()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $bo = $this->customer('Bo', null, tagged: false);
        $roof = $this->caseFile($anna, 'Tag', '101');

        $this->actingAs($this->user)->postJson('/api/broadcasts/preview', ['customer_ids' => [$anna->id, $bo->id], 'case_file_ids' => [$roof->id]])
            ->assertOk()
            ->assertJsonPath('preview.audience', 'mixed')
            ->assertJsonPath('preview.recipients.0.id', null)
            ->assertJsonPath('preview.recipients.0.address', 'anna@example.com')
            ->assertJsonPath('preview.recipients.1.status', 'skipped')
            ->assertJsonPath('preview.recipients.2.caseFile.id', $roof->id)
            ->assertJsonPath('preview.doubled', ['customers' => 1, 'max' => 2])
            ->assertJsonPath('preview.withoutCase', 1)
            ->assertJsonPath('preview.placeholders', ['navn', 'sag', 'sagsnr', 'adresse']);

        // Everybody taken off again is a list like any other.
        $this->actingAs($this->user)->postJson('/api/broadcasts/preview', ['customer_ids' => [], 'case_file_ids' => []])
            ->assertOk()
            ->assertJsonPath('preview.recipients', []);

        $foreign = Customer::factory()->create();
        $this->actingAs($this->user)->postJson('/api/broadcasts/preview', ['customer_ids' => [$foreign->id]])
            ->assertJsonValidationErrors('ids');

        $this->assertDatabaseCount('broadcasts', 0);
        $this->assertDatabaseCount('broadcast_recipients', 0);
    }

    public function test_a_draft_is_saved_with_its_message_even_with_nobody_left_on_it()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id], 'subject' => 'Nyhed', 'body_html' => '<p>Hej<script>x</script></p>'])
            ->assertCreated()
            ->assertJsonPath('broadcast.subject', 'Nyhed')
            ->assertJsonPath('broadcast.bodyHtml', '<p>Hej</p>')
            ->assertJsonPath('broadcast.sentAt', null);

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [], 'subject' => 'Kun emne', 'body_html' => '<p></p>'])
            ->assertCreated()
            ->assertJsonCount(0, 'broadcast.recipients');
        $this->assertCount(0, $this->transport->sent);
    }

    public function test_a_new_broadcast_can_be_sent_at_once_and_leaves_no_draft_when_it_cannot()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $body = ['customer_ids' => [$anna->id], 'subject' => '', 'body_html' => '<p>Hej {navn}</p>', 'send' => true];

        $this->actingAs($this->user)->postJson('/api/broadcasts', $body)->assertJsonValidationErrors('subject');
        $this->assertDatabaseCount('broadcasts', 0);
        $this->assertDatabaseCount('broadcast_recipients', 0);
        $this->assertCount(0, $this->transport->sent);

        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', ['subject' => 'Nyhed'] + $body)
            ->assertCreated()
            ->json('broadcast.id');
        $this->assertNotNull(Broadcast::findOrFail($id)->sent_at);
        $this->assertSame(['anna@example.com'], collect($this->transport->sent)->pluck('to')->all());
    }

    public function test_sending_to_sager_writes_once_per_sag_and_says_who_gets_two()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $roof = $this->caseFile($anna, 'Tag', '101');
        $facade = $this->caseFile($anna, 'Facade', '102');

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['case_file_ids' => [$roof->id, $facade->id]])
            ->assertCreated()
            ->assertJsonCount(2, 'broadcast.recipients')
            ->assertJsonPath('broadcast.doubled', ['customers' => 1, 'max' => 2])
            ->assertJsonPath('broadcast.placeholders', ['navn', 'sag', 'sagsnr', 'adresse']);
    }

    public function test_only_the_firms_own_customers_and_open_sager_can_be_picked()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $closed = $this->caseFile($anna, 'Lukket', '103', closed: true);
        $foreign = Customer::factory()->create();

        $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id, $foreign->id]])
            ->assertJsonValidationErrors('ids');
        $this->actingAs($this->user)->postJson('/api/broadcasts', ['case_file_ids' => [$closed->id]])
            ->assertJsonValidationErrors('ids');
        // A sag's id is not a customer's.
        $this->actingAs($this->user)->postJson('/api/broadcasts', ['case_file_ids' => [$anna->id + 1000]])
            ->assertJsonValidationErrors('ids');
        $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [], 'case_file_ids' => []])
            ->assertJsonValidationErrors('ids');

        $this->assertDatabaseCount('broadcasts', 0);
    }

    public function test_customers_and_sager_mix_and_a_draft_takes_more_without_doubling_anyone()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $bo = $this->customer('Bo', 'bo@example.com', tagged: false);
        $roof = $this->caseFile($bo, 'Tag', '101');

        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id], 'case_file_ids' => [$roof->id]])
            ->assertCreated()
            ->assertJsonPath('broadcast.audience', 'mixed')
            ->assertJsonPath('broadcast.withoutCase', 1)
            ->assertJsonPath('broadcast.placeholders', ['navn', 'sag', 'sagsnr', 'adresse'])
            ->json('broadcast.id');

        // Anna and the roof are already on it; Bo himself is new.
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/recipients", ['customer_ids' => [$anna->id, $bo->id], 'case_file_ids' => [$roof->id]])
            ->assertOk()
            ->assertJsonCount(3, 'broadcast.recipients')
            ->assertJsonPath('broadcast.withoutCase', 2);
    }

    public function test_a_sag_placeholder_needs_a_fallback_when_someone_is_about_no_sag()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $bo = $this->customer('Bo', 'bo@example.com', tagged: false);
        $roof = $this->caseFile($bo, 'Tag', '101');
        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id], 'case_file_ids' => [$roof->id]])->json('broadcast.id');

        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => 'Om {sag}', 'body_html' => '<p>Hej {navn}</p>']);
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertJsonValidationErrors('body_html');
        $this->assertCount(0, $this->transport->sent);

        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => 'Om {sag|jeres opgave}']);
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();

        $this->assertEqualsCanonicalizing(['Om jeres opgave', 'Om Tag'], collect($this->transport->sent)->pluck('subject')->all());
    }

    public function test_sag_placeholders_go_away_with_the_last_sag()
    {
        $anna = $this->customer('Anna', 'anna@example.com', tagged: false);
        $bo = $this->customer('Bo', 'bo@example.com', tagged: false);
        $roof = $this->caseFile($bo, 'Tag', '101');
        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id], 'case_file_ids' => [$roof->id]])->json('broadcast.id');
        $row = BroadcastRecipient::where('case_file_id', $roof->id)->sole();

        $this->actingAs($this->user)->deleteJson("/api/broadcasts/{$id}/recipients/{$row->id}")
            ->assertJsonPath('broadcast.placeholders', ['navn']);

        // Typed by hand it is refused as unfillable, not as missing a fallback.
        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => 'Om {sag}', 'body_html' => '<p>Hej {navn}</p>']);
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")
            ->assertJsonPath('errors.body_html', [__('broadcasts.unknown_placeholders', ['placeholders' => '{sag}'])]);

        // One left over with a fallback still reads right, so it may go out.
        $this->actingAs($this->user)->patchJson("/api/broadcasts/{$id}", ['subject' => 'Om {sag|jeres opgave}']);
        $this->actingAs($this->user)->postJson("/api/broadcasts/{$id}/send")->assertOk();
        $this->assertSame('Om jeres opgave', $this->transport->sent[0]->subject);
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

        // Quiet: still archived, the list order untouched.
        $conversation->refresh();
        $this->assertSame(ConversationStatus::Archived, $conversation->status);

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
        $anna = Customer::where('name', 'Anna')->sole();
        $this->actingAs($other)->postJson('/api/broadcasts', ['customer_ids' => [$anna->id]])
            ->assertJsonValidationErrors('ids');
    }

    private function draft(string $audience, string $subject, string $bodyHtml): int
    {
        // Everything carrying the tag, as if picked from the list filtered to it.
        $ids = $audience === 'customers'
            ? $this->corporation->customers()->withAllTags([$this->tag->id])->pluck('id')->all()
            : $this->corporation->caseFiles()->open()->withAllTags([$this->tag->id])->pluck('id')->all();

        $id = $this->actingAs($this->user)->postJson('/api/broadcasts', [$audience === 'customers' ? 'customer_ids' : 'case_file_ids' => $ids])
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
