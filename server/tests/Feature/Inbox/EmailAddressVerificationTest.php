<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\ChannelStatus;
use App\Enums\Module;
use App\Inbox\ChannelAvailability;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Inbox\Email\Verification\DomainStatus;
use App\Inbox\Email\Verification\DomainVerifier;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Inbox\Email\Verification\IngestAddresses;
use App\Models\Corporation;
use App\Models\CorporationAddress;
use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * A firm keeps its own mailbox and forwards it to us; a mailbox may send
 * only once both directions are proved (docs/email-plan.md decisions 3 and
 * 13). These tests play the forward by handing the forwarding check what a
 * webhook would.
 */
class EmailAddressVerificationTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    /** @var object{sent: list<OutboundEmail>} */
    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inbox.email.ingest_domain' => 'ind.commlink.test']);
        Sleep::fake();

        $this->corporation = Corporation::factory()->create(['name' => 'Jensen VVS']);
        $this->corporation->modules()->create(['module' => Module::Email]);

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
    }

    public function test_attaching_a_mailbox_gives_it_a_random_ingest_address_and_leaves_it_unable_to_send()
    {
        $this->artisan('app:attach-address', [
            '--corporation' => 'Jensen VVS',
            '--type' => 'email',
            '--address' => 'Booking@Firma.dk',
        ])
            ->expectsOutputToContain('@ind.commlink.test')
            ->assertSuccessful();

        $address = $this->corporation->addresses()->sole();

        $this->assertSame('booking@firma.dk', $address->value);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $address->inbound_alias);
        $this->assertNull($address->verified_at);
        $this->assertSame(ChannelStatus::Unavailable, $this->availability());
    }

    public function test_mail_delivered_to_an_ingest_alias_routes_to_the_mailbox_it_belongs_to()
    {
        $address = $this->mailbox();
        $ingest = app(IngestAddresses::class);

        $this->assertTrue($address->is($ingest->resolve($address->inbound_alias.'@IND.commlink.test')));
        $this->assertNull($ingest->resolve('somebody-else@ind.commlink.test'));
    }

    public function test_the_subdomain_variant_routes_by_the_public_address_itself()
    {
        $address = $this->mailbox('booking@post.firma.dk');

        $this->assertTrue($address->is(app(IngestAddresses::class)->resolve('booking@post.firma.dk')));
    }

    public function test_an_intact_forward_and_a_verified_domain_let_the_mailbox_send()
    {
        $address = $this->mailbox();

        $this->artisan('app:verify-email-address', ['address' => 'booking@firma.dk', '--wait' => 0, '--dns-verified' => true])
            ->assertFailed();

        $this->assertTrue($this->forward($address, $this->lastTest()));

        $address->refresh();
        $this->assertSame([], $address->forwarding_check_result);
        $this->assertNotNull($address->verified_at);
        $this->assertSame(ChannelStatus::Active, $this->availability());
        $this->assertTrue(Event::where('type', 'corporation.address_verified')->exists());

        $this->artisan('app:verify-email-address', ['address' => 'booking@firma.dk', '--status' => true])
            ->expectsOutputToContain('can send')
            ->assertSuccessful();
    }

    public function test_the_test_mail_carries_its_token_in_a_header_the_message_id_and_the_subject()
    {
        $address = $this->mailbox();

        app(ForwardingCheck::class)->start($address);

        $token = $address->refresh()->forwarding_check_token;
        $test = $this->lastTest();

        $this->assertSame('booking@firma.dk', $test->to);
        $this->assertSame($token, $test->headers[ForwardingCheck::HEADER]);
        $this->assertStringContainsString($token, $test->messageId);
        $this->assertStringContainsString($token, $test->subject);
    }

    public function test_a_forwarded_test_never_becomes_a_conversation()
    {
        $address = $this->mailbox();
        app(ForwardingCheck::class)->start($address);

        $this->forward($address, $this->lastTest());

        $this->assertSame(0, $this->corporation->conversations()->count());
    }

    public function test_ordinary_mail_is_left_for_ingest()
    {
        $address = $this->mailbox();

        $this->assertFalse(app(ForwardingCheck::class)->intercept([
            'from' => 'anna@example.com',
            'subject' => 'Hej',
            'message_id' => 'abc@example.com',
        ], $address));
    }

    public function test_a_client_side_forward_that_rewrites_the_sender_fails()
    {
        $this->assertFailsWith('from_rewritten', ['from' => 'booking@firma.dk']);
    }

    public function test_a_replaced_message_id_fails()
    {
        $this->assertFailsWith('message_id_replaced', ['message_id' => 'new-id@outlook.com']);
    }

    public function test_stripped_headers_fail_but_the_test_is_still_recognised_by_its_subject()
    {
        $this->assertFailsWith('header_stripped', ['headers' => []]);
    }

    public function test_a_test_marked_as_spam_fails()
    {
        $this->assertFailsWith('marked_as_spam', ['spam' => true]);
    }

    public function test_a_forward_to_another_firms_ingest_address_fails()
    {
        $address = $this->mailbox();
        $other = Corporation::factory()->create();
        $elsewhere = $other->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'kontakt@andet.dk',
            'is_primary' => true,
            'inbound_alias' => 'aaaaaaaaaaaaaaaa',
        ]);

        app(ForwardingCheck::class)->start($address);
        $this->forward($elsewhere, $this->lastTest());

        $this->assertContains('wrong_ingest_address', $address->refresh()->forwarding_check_result);
    }

    public function test_a_failing_rerun_takes_away_an_address_that_could_send()
    {
        $address = $this->mailbox();
        $address->update(['dns_verified_at' => now(), 'forwarding_verified_at' => now(), 'verified_at' => now()]);

        app(ForwardingCheck::class)->start($address);
        $this->forward($address, $this->lastTest(), ['from' => 'booking@firma.dk']);

        $address->refresh();
        $this->assertNull($address->forwarding_verified_at);
        $this->assertNull($address->verified_at);
        $this->assertSame(ChannelStatus::Unavailable, $this->availability());
        $this->assertTrue(Event::where('type', 'corporation.address_verification_failed')->exists());
    }

    public function test_a_test_that_never_arrives_is_reported_and_proves_nothing()
    {
        $this->mailbox();

        $this->artisan('app:verify-email-address', ['address' => 'booking@firma.dk', '--wait' => 0, '--dns-verified' => true])
            ->expectsOutputToContain('has not arrived')
            ->assertFailed();
    }

    public function test_the_domain_is_not_assumed_verified_when_nobody_can_tell()
    {
        $address = $this->mailbox();

        app(ForwardingCheck::class)->start($address);
        $this->forward($address, $this->lastTest());

        $this->artisan('app:verify-email-address', ['address' => 'booking@firma.dk', '--status' => true])
            ->expectsOutputToContain('--dns-verified')
            ->assertFailed();

        $this->assertNull($address->refresh()->verified_at);
    }

    public function test_the_domain_check_asks_about_the_sending_domain_when_there_is_one()
    {
        $address = $this->mailbox();
        $address->update(['sending_domain' => 'mg.firma.dk']);
        $asked = new class implements DomainVerifier
        {
            public ?string $domain = null;

            public function check(string $domain): DomainStatus
            {
                $this->domain = $domain;

                return new DomainStatus(true, 'ok');
            }
        };
        $this->app->instance(DomainVerifier::class, $asked);

        $this->artisan('app:verify-email-address', ['address' => 'booking@firma.dk', '--status' => true])
            ->expectsOutputToContain('mg.firma.dk');

        $this->assertSame('mg.firma.dk', $asked->domain);
    }

    public function test_a_late_copy_of_a_superseded_test_is_dropped_unjudged()
    {
        $address = $this->mailbox();
        $check = app(ForwardingCheck::class);

        $check->start($address);
        $stale = $this->lastTest();
        $check->start($address);

        $this->assertTrue($this->forward($address, $stale));
        $this->assertNull($address->refresh()->forwarding_check_result);
    }

    public function test_an_unknown_address_is_refused()
    {
        $this->artisan('app:verify-email-address', ['address' => 'nobody@firma.dk'])
            ->assertFailed();
    }

    private function mailbox(string $value = 'booking@firma.dk'): CorporationAddress
    {
        return $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => $value,
            'is_primary' => true,
            'inbound_alias' => bin2hex(random_bytes(8)),
        ]);
    }

    private function lastTest(): OutboundEmail
    {
        return end($this->transport->sent);
    }

    /**
     * Hand the check what the webhook would after the firm's server
     * redirected the test to this address's ingest alias, with whatever the
     * forward changed on the way.
     *
     * @param  array<string, mixed>  $changes
     */
    private function forward(CorporationAddress $deliveredTo, OutboundEmail $test, array $changes = []): bool
    {
        return app(ForwardingCheck::class)->intercept(array_merge([
            'from' => $test->from,
            'to' => $test->to,
            'subject' => $test->subject,
            'message_id' => '<'.$test->messageId.'>',
            'headers' => $test->headers,
            'spam' => false,
        ], $changes), $deliveredTo);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function assertFailsWith(string $failure, array $changes): void
    {
        $address = $this->mailbox();
        app(ForwardingCheck::class)->start($address);

        $this->assertTrue($this->forward($address, $this->lastTest(), $changes));

        $address->refresh();
        $this->assertSame([$failure], $address->forwarding_check_result);
        $this->assertNull($address->forwarding_verified_at);
        $this->assertNull($address->verified_at);
    }

    private function availability(): ChannelStatus
    {
        return app(ChannelAvailability::class)->forCorporation($this->corporation->refresh(), AddressType::Email);
    }
}
