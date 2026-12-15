<?php

namespace Tests\Feature\Inbox;

use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\MailgunEmailTransport;
use App\Inbox\Email\Verification\MailgunDomainVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * Mailgun's HTTP API, faked: what goes on the wire when we send, the fence
 * that keeps non-production sends away from real people, and what the
 * domain check reads.
 */
class MailgunTransportTest extends TestCase
{
    public function test_a_send_posts_to_the_eu_api_on_the_senders_domain_with_our_threading_headers()
    {
        Http::fake(['*' => Http::response(['id' => '<x@mailgun>', 'message' => 'Queued'])]);

        $id = $this->transport(production: true)->send($this->email());

        $this->assertSame('ours@firma.dk', $id);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.eu.mailgun.net/v3/firma.dk/messages'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('api:key-test'))
                && $request['from'] === 'booking@firma.dk'
                && $request['to'] === 'anna@example.com'
                && $request['h:Message-Id'] === '<ours@firma.dk>'
                && $request['h:In-Reply-To'] === '<b@x>'
                && $request['h:References'] === '<a@x> <b@x>'
                && $request['h:X-Commlink-Forwarding-Check'] === 'tok'
                && $request['o:tracking'] === 'no'
                && $request['html'] === '<p>Hej</p>';
        });
    }

    public function test_outside_production_only_allowed_recipients_are_mailed()
    {
        Http::fake();

        try {
            $this->transport(production: false, allowed: ['dev@commlink.test'])->send($this->email());
            $this->fail('A recipient off the list was mailed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('body', $e->errors());
        }

        Http::assertNothingSent();
    }

    public function test_a_whole_domain_can_be_allowed()
    {
        Http::fake(['*' => Http::response(['message' => 'Queued'])]);

        $this->transport(production: false, allowed: ['@example.com'])->send($this->email());

        Http::assertSentCount(1);
    }

    public function test_an_empty_list_outside_production_mails_nobody()
    {
        Http::fake();

        $this->expectException(ValidationException::class);

        $this->transport(production: false, allowed: [])->send($this->email());
    }

    public function test_a_refusal_is_told_to_the_sender()
    {
        Http::fake(['*' => Http::response(['message' => 'Domain firma.dk is not allowed to send'], 400)]);

        try {
            $this->transport(production: true)->send($this->email());
            $this->fail('A refusal went unreported.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not allowed to send', $e->errors()['body'][0]);
        }
    }

    public function test_a_server_error_is_left_to_fail_and_be_retried()
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->expectException(RequestException::class);

        $this->transport(production: true)->send($this->email());
    }

    public function test_it_refuses_to_run_without_an_api_key()
    {
        $this->expectException(RuntimeException::class);

        (new MailgunEmailTransport(app(Factory::class), 'https://api.eu.mailgun.net', null, true, []))->send($this->email());
    }

    public function test_an_active_domain_is_verified()
    {
        Http::fake(['*/v4/domains/firma.dk' => Http::response(['domain' => ['state' => 'active']])]);

        $this->assertTrue($this->verifier()->check('firma.dk')->verified);
    }

    public function test_an_unverified_domain_lists_only_the_records_still_missing()
    {
        Http::fake(['*/v4/domains/firma.dk' => Http::response([
            'domain' => ['state' => 'unverified'],
            'sending_dns_records' => [
                ['record_type' => 'TXT', 'name' => 'firma.dk', 'value' => 'v=spf1 include:mailgun.org ~all', 'valid' => 'valid'],
                ['record_type' => 'TXT', 'name' => 'pic._domainkey.firma.dk', 'value' => 'k=rsa; p=MIG', 'valid' => 'unknown'],
            ],
        ])]);

        $status = $this->verifier()->check('firma.dk');

        $this->assertFalse($status->verified);
        $this->assertStringContainsString('pic._domainkey.firma.dk', $status->detail);
        $this->assertStringNotContainsString('v=spf1', $status->detail);
    }

    public function test_a_domain_mailgun_does_not_know_fails_with_an_instruction()
    {
        Http::fake(['*' => Http::response(['message' => 'Domain not found'], 404)]);

        $status = $this->verifier()->check('firma.dk');

        $this->assertFalse($status->verified);
        $this->assertStringContainsString('not added to Mailgun', $status->detail);
    }

    public function test_without_an_api_key_the_domain_check_cannot_tell()
    {
        Http::fake();

        $status = (new MailgunDomainVerifier(app(Factory::class), 'https://api.eu.mailgun.net', ''))->check('firma.dk');

        $this->assertNull($status->verified);
        Http::assertNothingSent();
    }

    /**
     * @param  list<string>  $allowed
     */
    public function test_an_address_with_its_own_sending_domain_sends_through_it_as_the_parent_domain()
    {
        Http::fake(['*' => Http::response(['id' => '<x@mg.firma.dk>'])]);

        $email = $this->email();
        $this->transport(true)->send(new OutboundEmail(
            from: $email->from,
            to: $email->to,
            subject: $email->subject,
            text: $email->text,
            html: $email->html,
            messageId: $email->messageId,
            sendingDomain: 'mg.firma.dk',
        ));

        Http::assertSent(fn ($request) => $request->url() === 'https://api.eu.mailgun.net/v3/mg.firma.dk/messages'
            && $request['from'] === 'booking@firma.dk');
    }

    private function transport(bool $production, array $allowed = []): MailgunEmailTransport
    {
        return new MailgunEmailTransport(app(Factory::class), 'https://api.eu.mailgun.net', 'key-test', $production, $allowed);
    }

    private function verifier(): MailgunDomainVerifier
    {
        return new MailgunDomainVerifier(app(Factory::class), 'https://api.eu.mailgun.net', 'key-test');
    }

    private function email(): OutboundEmail
    {
        return new OutboundEmail(
            from: 'booking@firma.dk',
            to: 'anna@example.com',
            subject: 'Vandskade',
            text: 'Hej',
            html: '<p>Hej</p>',
            messageId: 'ours@firma.dk',
            inReplyTo: 'b@x',
            references: ['a@x', 'b@x'],
            headers: ['X-Commlink-Forwarding-Check' => 'tok'],
        );
    }
}
