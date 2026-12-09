<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\MessageDirection;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\Sms\SmsChannelAdapter;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Thread;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * What happens to a text on its way in: the SMS adapter turning a neutral
 * payload into a canonical inbound, then the ingest filing it against a
 * person, an address and a thread.
 *
 * Deliberately not driven over HTTP. There is no inbound webhook at all
 * right now — Twilio's is deleted and Sinch's arrives in slice 3 of
 * docs/sinch-plan.md — and none of what is asserted here belongs to a
 * provider anyway. The webhook's own concerns (a valid signature, a number
 * we do not own, an unreadable body) are tested with the webhook.
 */
class InboundSmsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_text_from_an_unknown_number_opens_an_anonymous_conversation()
    {
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'My radiator is leaking.');

        $identity = Identity::sole();
        $this->assertSame('+4520123456', $identity->value);
        $this->assertSame(AddressType::Phone, $identity->address_type);
        $this->assertSame($corporation->id, $identity->corporation_id);

        $conversation = Conversation::sole();
        $this->assertTrue($conversation->isAnonymous());
        $this->assertSame('+4520123456', $conversation->display_name);

        $message = Message::sole();
        $this->assertSame('My radiator is leaking.', $message->body);
        $this->assertSame(MessageDirection::Inbound, $message->direction);
        $this->assertNull($message->user_id);
        $this->assertSame('SM1234567890', $message->channel_data['provider_id']);

        $this->assertNotNull($conversation->last_message_at);
        $this->assertNotNull(Event::where('type', 'message.received')->first());
        $this->assertNotNull(Event::where('type', 'conversation.started')->first());
    }

    public function test_a_second_text_lands_in_the_same_thread()
    {
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'First');
        $this->receive($corporation, from: '+4520123456', body: 'Second');

        $this->assertSame(1, Conversation::count());
        $this->assertSame(1, Identity::count());
        $this->assertSame(1, Thread::count());
        $this->assertSame(2, Message::count());
    }

    public function test_a_number_written_in_local_form_matches_the_address_we_already_hold()
    {
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'First');
        // Same person, written the way a human would.
        $this->receive($corporation, from: '20123456', body: 'Second');

        $this->assertSame(1, Identity::count());
        $this->assertSame(2, Message::count());
    }

    public function test_the_same_number_texting_two_firms_stays_two_conversations()
    {
        $first = $this->corporationWithNumber('+4533221100');
        $second = $this->corporationWithNumber('+4533221101');

        $this->receive($first, from: '+4520123456', body: 'To the first firm');
        $this->receive($second, from: '+4520123456', body: 'To the second firm');

        $this->assertSame(2, Conversation::count());
        $this->assertSame(1, $first->conversations()->count());
        $this->assertSame(1, $second->conversations()->count());
    }

    public function test_a_sender_that_is_not_a_usable_number_is_refused()
    {
        $this->corporationWithNumber('+4533221100');

        // Nothing to file it under. The adapter says so rather than inventing
        // an address, which is what lets the webhook answer the provider
        // properly instead of half-ingesting.
        $this->expectException(InvalidArgumentException::class);

        app(SmsChannelAdapter::class)->receive([
            'from' => 'not-a-number',
            'to' => '+4533221100',
            'body' => 'Hello',
        ]);
    }

    public function test_a_picture_texted_in_is_fetched_and_kept()
    {
        Storage::fake();
        Http::fake(['*' => Http::response('the-image-bytes', 200)]);
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'Looks like this', media: [
            ['url' => 'https://media.example.test/ME1', 'contentType' => 'image/jpeg'],
        ]);

        $attachment = MessageAttachment::sole();
        $this->assertSame('image/jpeg', $attachment->content_type);
        $this->assertSame(strlen('the-image-bytes'), $attachment->byte_size);
        $this->assertSame($corporation->id, $attachment->corporation_id);
        $this->assertSame(Message::sole()->id, $attachment->message_id);
        Storage::assertExists($attachment->path);
        $this->assertSame('the-image-bytes', Storage::get($attachment->path));

        // Fetched with no credentials of any provider's: which ones a media
        // URL wants is the channel's business, and moving this fetch behind
        // the adapter is item 1 of docs/email-attachments-plan.md.
        Http::assertSent(fn ($request) => $request->url() === 'https://media.example.test/ME1'
            && ! $request->hasHeader('Authorization'));
    }

    public function test_several_pictures_in_one_text_are_all_kept()
    {
        Storage::fake();
        Http::fake(['*' => Http::response('bytes', 200)]);
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: '', media: [
            ['url' => 'https://media.example.test/ME1', 'contentType' => 'image/jpeg'],
            ['url' => 'https://media.example.test/ME2', 'contentType' => 'image/png'],
        ]);

        $this->assertSame(2, MessageAttachment::count());
        $this->assertSame(1, Message::count());
    }

    public function test_media_that_is_not_a_picture_is_ignored()
    {
        Storage::fake();
        Http::fake();
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'My card', media: [
            ['url' => 'https://media.example.test/ME1', 'contentType' => 'text/x-vcard'],
        ]);

        // The text still arrives; only the attachment is dropped.
        $this->assertSame('My card', Message::sole()->body);
        $this->assertSame(0, MessageAttachment::count());
        Http::assertNothingSent();
    }

    public function test_a_picture_that_cannot_be_fetched_does_not_lose_the_message()
    {
        Storage::fake();
        Http::fake(['*' => Http::response('nope', 500)]);
        $corporation = $this->corporationWithNumber('+4533221100');

        $this->receive($corporation, from: '+4520123456', body: 'Looks like this', media: [
            ['url' => 'https://media.example.test/ME1', 'contentType' => 'image/jpeg'],
        ]);

        $this->assertSame('Looks like this', Message::sole()->body);
        $this->assertSame(0, MessageAttachment::count());
    }

    public function test_a_picture_that_cannot_be_written_leaves_no_row_behind()
    {
        Http::fake(['*' => Http::response('the-image-bytes', 200)]);
        $corporation = $this->corporationWithNumber('+4533221100');

        // Storage that accepts the call and quietly does nothing — what a
        // misconfigured bucket actually looks like.
        Storage::shouldReceive('put')->andReturn(false);

        $this->receive($corporation, from: '+4520123456', body: 'Looks like this', media: [
            ['url' => 'https://media.example.test/ME1', 'contentType' => 'image/jpeg'],
        ]);

        $this->assertSame('Looks like this', Message::sole()->body);
        $this->assertSame(0, MessageAttachment::count());
    }

    private function corporationWithNumber(string $number): Corporation
    {
        return Corporation::factory()->texting($number)->create();
    }

    /**
     * The real pipeline: the adapter normalizing a neutral payload, then the
     * same ingest any webhook would call.
     *
     * @param  list<array{url: string, contentType: string}>  $media
     */
    private function receive(Corporation $corporation, string $from, string $body, array $media = []): Message
    {
        $adapter = app(SmsChannelAdapter::class);

        return app(IngestInboundMessage::class)->handle($corporation, $adapter, $adapter->receive([
            'from' => $from,
            'to' => $corporation->primaryAddress(AddressType::Phone)->value,
            'body' => $body,
            'provider_id' => 'SM1234567890',
            'media' => $media,
        ]));
    }
}
