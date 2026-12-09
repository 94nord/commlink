<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Inbox\ChannelRegistry;
use App\Inbox\Sms\SmsChannelAdapter;
use Tests\TestCase;

class SmsChannelAdapterTest extends TestCase
{
    public function test_it_normalizes_the_sender_into_a_canonical_address()
    {
        $inbound = app(SmsChannelAdapter::class)->receive([
            'from' => '20123456',
            'to' => '+4533221100',
            'body' => 'Hello',
            'provider_id' => 'SM123',
        ]);

        $this->assertSame('+4520123456', $inbound->address);
        $this->assertSame('Hello', $inbound->body);
        $this->assertNull($inbound->threadKey);
    }

    public function test_it_keeps_the_provider_details_out_of_the_core_and_in_channel_data()
    {
        $inbound = app(SmsChannelAdapter::class)->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => 'Hello',
            'provider_id' => 'SM123',
        ]);

        $this->assertSame([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'provider_id' => 'SM123',
        ], $inbound->channelData);
    }

    public function test_an_empty_text_is_still_a_message()
    {
        $inbound = app(SmsChannelAdapter::class)->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => '',
        ]);

        $this->assertSame('', $inbound->body);
        $this->assertArrayNotHasKey('provider_id', $inbound->channelData);
    }

    public function test_it_uses_the_send_time_when_the_provider_reports_one()
    {
        $inbound = app(SmsChannelAdapter::class)->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => 'Hello',
            'sent_at' => '2026-08-28T09:15:00Z',
        ]);

        $this->assertSame('2026-08-28 09:15:00', $inbound->sentAt->utc()->toDateTimeString());
    }

    public function test_arrival_stands_in_when_no_send_time_is_reported()
    {
        // Some providers report only when they themselves received it, and
        // some say nothing at all — the message still needs a time, and now
        // is the closest truth available.
        $this->freezeTime();

        $inbound = app(SmsChannelAdapter::class)->receive([
            'from' => '+4520123456',
            'to' => '+4533221100',
            'body' => 'Hello',
        ]);

        $this->assertTrue($inbound->sentAt->equalTo(now()));
    }

    public function test_sms_declares_that_it_does_not_thread()
    {
        $capabilities = app(SmsChannelAdapter::class)->capabilities();

        $this->assertFalse($capabilities->threadsByKey);
        // MMS pictures arrive on the same number.
        $this->assertTrue($capabilities->supportsAttachments);
        $this->assertSame(1600, $capabilities->maxBodyLength);
    }

    public function test_sms_reaches_a_phone_address_not_an_sms_address()
    {
        // The distinction that keeps one person as one conversation: a text,
        // a picture message and a voicemail are three channels reaching one
        // kind of address, so they share an identity, a thread and a
        // conversation rather than fragmenting the person.
        $this->assertSame(AddressType::Phone, app(SmsChannelAdapter::class)->addressType());
        $this->assertSame(AddressType::Phone, Channel::Sms->addressType());
        $this->assertSame(Channel::Sms, AddressType::Phone->defaultChannel());
    }

    public function test_the_registry_resolves_the_sms_adapter()
    {
        $registry = app(ChannelRegistry::class);

        $this->assertTrue($registry->supports(Channel::Sms));
        $this->assertSame(Channel::Sms, $registry->for(Channel::Sms)->channel());
        $this->assertContains(Channel::Sms, $registry->channels());
    }
}
