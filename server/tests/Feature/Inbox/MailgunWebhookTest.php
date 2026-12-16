<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Module;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Models\Corporation;
use App\Models\CorporationAddress;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Mail arriving through Mailgun: signed, routed by the envelope recipient,
 * and translated into the neutral inbound payload. The forwarding check and
 * the spam and module rules sit in front of ingest.
 */
class MailgunWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_KEY = 'whsec-test';

    private const PATH_TOKEN = 'path-secret';

    private const ALIAS = '0123456789abcdef';

    private Corporation $corporation;

    private CorporationAddress $address;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbox.email.mailgun.webhook_signing_key' => self::SIGNING_KEY,
            'inbox.email.webhook_token' => self::PATH_TOKEN,
            'inbox.email.ingest_domain' => 'ind.commlink.test',
        ]);

        $this->corporation = Corporation::factory()->create();
        $this->corporation->modules()->create(['module' => Module::Email]);
        $this->address = $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'booking@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
            'inbound_alias' => self::ALIAS,
        ]);
    }

    public function test_mail_forwarded_to_the_ingest_alias_lands_in_the_firms_inbox()
    {
        $this->deliver([
            'stripped-text' => 'Tirsdag passer fint.',
            'body-plain' => "Tirsdag passer fint.\n\n> Hvornår passer det?",
        ])->assertNoContent();

        $message = $this->corporation->messages()->sole();

        $this->assertSame('Tirsdag passer fint.', $message->body);
        $this->assertSame("Tirsdag passer fint.\n\n> Hvornår passer det?", $message->channel_data['body_plain']);
        $this->assertSame('booking@firma.dk', $message->channel_data['to']);
        $this->assertSame('first@mail.example.com', $message->channel_data['message_id']);
    }

    public function test_the_full_plain_part_is_used_when_mailgun_could_not_strip_it()
    {
        $this->deliver(['stripped-text' => '', 'body-plain' => 'Hele teksten'])->assertNoContent();

        $this->assertSame('Hele teksten', $this->corporation->messages()->sole()->body);
    }

    public function test_mailguns_quote_stripped_html_is_preferred_over_the_full_one()
    {
        $this->deliver([
            'stripped-text' => 'Tirsdag passer fint.',
            'stripped-html' => '<p>Tirsdag passer fint.</p>',
            'body-html' => '<p>Tirsdag passer fint.</p><p>Gammel tråd</p>',
        ])->assertNoContent();

        $html = (string) $this->corporation->messages()->sole()->body_html;
        $this->assertStringContainsString('Tirsdag passer fint.', $html);
        $this->assertStringNotContainsString('Gammel tråd', $html);
    }

    public function test_a_reply_threads_by_the_headers_mailgun_hands_over()
    {
        $this->deliver([], ['Message-Id' => '<first@mail.example.com>', 'Subject' => 'Vandskade']);
        $this->deliver(['token' => 'second', 'subject' => 'SV: noget helt andet'], [
            'Message-Id' => '<second@mail.example.com>',
            'In-Reply-To' => '<first@mail.example.com>',
            'References' => '<first@mail.example.com>',
        ])->assertNoContent();

        $this->assertSame(1, Message::query()->distinct()->count('thread_id'));
    }

    public function test_a_subdomain_firm_is_routed_by_its_own_address()
    {
        $this->address->update(['value' => 'booking@post.firma.dk']);

        $this->deliver(['recipient' => 'booking@post.firma.dk'])->assertNoContent();

        $this->assertSame(1, $this->corporation->messages()->count());
    }

    public function test_an_out_of_office_is_recognised_from_the_headers_mailgun_hands_over()
    {
        $this->deliver([], ['Auto-Submitted' => 'auto-replied'])->assertNoContent();

        $this->assertTrue($this->corporation->messages()->sole()->automatic);
    }

    public function test_an_unsigned_request_is_refused()
    {
        $this->deliver(['signature' => str_repeat('0', 64)])->assertUnauthorized();

        $this->assertSame(0, Message::count());
    }

    public function test_a_signature_made_with_the_api_key_is_refused()
    {
        config(['inbox.email.mailgun.api_key' => 'key-api']);

        $this->deliver([], [], signWith: 'key-api')->assertUnauthorized();
    }

    public function test_it_fails_closed_without_a_signing_key()
    {
        config(['inbox.email.mailgun.webhook_signing_key' => '']);

        $this->deliver()->assertUnauthorized();
    }

    public function test_the_wrong_path_token_is_not_found()
    {
        $this->deliver([], [], path: 'guessed')->assertNotFound();
    }

    public function test_an_old_signature_is_refused()
    {
        $this->deliver(['timestamp' => (string) now()->subHours(10)->getTimestamp()])->assertUnauthorized();
    }

    public function test_a_replayed_delivery_is_not_filed_twice()
    {
        $this->deliver()->assertNoContent();
        $this->deliver()->assertNoContent();

        $this->assertSame(1, Message::count());
    }

    public function test_spam_is_dropped_before_ingest()
    {
        $this->deliver([], ['X-Mailgun-Sflag' => 'Yes'])->assertNoContent();

        $this->assertSame(0, Message::count());
    }

    public function test_a_firm_switched_off_for_email_swallows_it_silently()
    {
        $this->corporation->modules()->where('module', Module::Email)->delete();

        $this->deliver()->assertNoContent();

        $this->assertSame(0, Message::count());
    }

    public function test_mail_for_nobody_stops_mailguns_retries()
    {
        $this->deliver(['recipient' => 'unknown@ind.commlink.test'])->assertStatus(406);
    }

    public function test_mail_without_a_sender_stops_mailguns_retries()
    {
        $this->deliver(['from' => '', 'sender' => ''])->assertStatus(406);
    }

    public function test_a_forwarding_test_is_judged_and_never_filed()
    {
        $transport = new class implements EmailTransport
        {
            /** @var list<OutboundEmail> */
            public array $sent = [];

            public function send(OutboundEmail $email): string
            {
                $this->sent[] = $email;

                return $email->messageId;
            }
        };
        $this->app->instance(EmailTransport::class, $transport);

        $this->address->update(['verified_at' => null, 'dns_verified_at' => now(), 'forwarding_verified_at' => null]);
        app(ForwardingCheck::class)->start($this->address);
        $test = end($transport->sent);

        $this->deliver(['from' => $test->from, 'subject' => $test->subject], [
            'Message-Id' => '<'.$test->messageId.'>',
            ForwardingCheck::HEADER => $test->headers[ForwardingCheck::HEADER],
            'Subject' => $test->subject,
        ])->assertNoContent();

        $this->address->refresh();
        $this->assertSame([], $this->address->forwarding_check_result);
        $this->assertNotNull($this->address->verified_at);
        $this->assertSame(0, Message::count());
    }

    public function test_a_forwarding_test_flagged_as_spam_is_reported_not_silently_dropped()
    {
        $this->app->instance(EmailTransport::class, new class implements EmailTransport
        {
            public function send(OutboundEmail $email): string
            {
                return $email->messageId;
            }
        });

        app(ForwardingCheck::class)->start($this->address);
        $token = $this->address->refresh()->forwarding_check_token;

        $this->deliver(['from' => app(ForwardingCheck::class)->sender()], [
            'Message-Id' => "<fwdcheck-{$token}@ind.commlink.test>",
            ForwardingCheck::HEADER => $token,
            'X-Mailgun-Sflag' => 'Yes',
        ])->assertNoContent();

        $this->assertSame(['marked_as_spam'], $this->address->refresh()->forwarding_check_result);
    }

    /**
     * Post what Mailgun's route would, signed unless the fields say
     * otherwise.
     *
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $headers
     */
    private function deliver(array $fields = [], array $headers = [], ?string $signWith = null, string $path = self::PATH_TOKEN): TestResponse
    {
        $headers = array_merge([
            'Message-Id' => '<first@mail.example.com>',
            'To' => 'booking@firma.dk',
            'Subject' => 'Vandskade',
            'Date' => 'Tue, 15 Dec 2026 10:00:00 +0100',
        ], $headers);

        $timestamp = $fields['timestamp'] ?? (string) now()->getTimestamp();
        $token = $fields['token'] ?? 'mailgun-token';

        $body = array_merge([
            'recipient' => self::ALIAS.'@ind.commlink.test',
            'sender' => 'anna@example.com',
            'from' => 'Anna Jensen <anna@example.com>',
            'subject' => $headers['Subject'],
            'body-plain' => 'Hej',
            'stripped-text' => 'Hej',
            'message-headers' => json_encode(array_map(
                fn (string $name, string $value) => [$name, $value],
                array_keys($headers),
                array_values($headers),
            )),
            'timestamp' => $timestamp,
            'token' => $token,
            'signature' => hash_hmac('sha256', $timestamp.$token, $signWith ?? self::SIGNING_KEY),
        ], $fields);

        return $this->withoutHeader('Origin')->post("/api/webhooks/mailgun/{$path}", $body);
    }
}
