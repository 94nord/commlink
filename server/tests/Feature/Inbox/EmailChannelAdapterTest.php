<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\Module;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\EmailChannelAdapter;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\EmailMessageId;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Email threading: one mailbox carries many unrelated exchanges, and which
 * one a reply belongs to is the whole difference between a readable inbox
 * and a scattered one.
 */
class EmailChannelAdapterTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    /** @var object{sent: list<OutboundEmail>} */
    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->create();
        $this->corporation->modules()->create(['module' => Module::Email]);
        $this->corporation->addresses()->create([
            'address_type' => AddressType::Email,
            'value' => 'kontakt@firma.dk',
            'is_primary' => true,
            'verified_at' => now(),
        ]);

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

    public function test_a_first_email_starts_an_exchange_named_by_its_subject()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        $thread = Thread::sole();
        $this->assertSame('Utæt radiator', $thread->subject);
        $this->assertSame('kontakt@firma.dk', $thread->corporationAddress->value);
        $this->assertSame(Channel::Email, Message::sole()->channel);
    }

    public function test_a_reply_naming_the_message_it_answers_lands_in_that_exchange()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');
        $this->receive(subject: 'SV: Utæt radiator', messageId: 'b@customer.dk', inReplyTo: 'a@customer.dk');

        $this->assertSame(1, Thread::count());
        $this->assertSame(2, Message::count());
    }

    public function test_a_reply_naming_a_message_in_the_middle_of_the_chain_still_lands()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');
        $this->receive(subject: 'SV: Utæt radiator', messageId: 'b@customer.dk', inReplyTo: 'a@customer.dk');

        // Replying to the second message, not the first — which is what a
        // mail client does whenever somebody scrolls up.
        $this->receive(
            subject: 'SV: Utæt radiator',
            messageId: 'c@customer.dk',
            inReplyTo: 'b@customer.dk',
            references: 'a@customer.dk b@customer.dk',
        );

        $this->assertSame(1, Thread::count());
        $this->assertSame(3, Message::count());
    }

    public function test_a_broken_chain_falls_back_to_the_subject()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        // No In-Reply-To at all — somebody wrote a fresh message with the
        // same subject, which a human would plainly call the same exchange.
        $this->receive(subject: 'SV: Utæt radiator', messageId: 'b@customer.dk');

        $this->assertSame(1, Thread::count());
    }

    public function test_danish_and_english_reply_prefixes_are_both_stripped()
    {
        foreach (['Re: Utæt radiator', 'SV: Utæt radiator', 'VS: Utæt radiator', 'Fwd: Utæt radiator', 'SV: Re: Utæt radiator'] as $subject) {
            $this->assertSame('utæt radiator', EmailChannelAdapter::normalizeSubject($subject));
        }
    }

    public function test_an_unrelated_email_starts_its_own_exchange()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');
        $this->receive(subject: 'Tilbud på nyt badeværelse', messageId: 'b@customer.dk');

        $this->assertSame(2, Thread::count());
        $this->assertSame(1, Customer::count());
    }

    public function test_one_persons_chain_never_reaches_another_persons_exchange()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk', from: 'anna@customer.dk');

        // A different sender quoting an id we hold under somebody else. It is
        // not their exchange, whatever their client claims.
        $this->receive(
            subject: 'SV: Utæt radiator',
            messageId: 'b@other.dk',
            inReplyTo: 'a@customer.dk',
            from: 'bo@other.dk',
        );

        $this->assertSame(2, Thread::count());
        $this->assertSame(2, Customer::count());
    }

    public function test_a_rich_body_is_sanitized_on_the_way_in_and_a_plain_one_derived()
    {
        $this->receive(
            subject: 'Utæt radiator',
            messageId: 'a@customer.dk',
            html: '<style>p{color:red}</style><div>Hej</div><script>alert(1)</script><p>Kommer I?</p>',
        );

        $message = Message::sole();
        $this->assertSame('Hej<p>Kommer I?</p>', $message->body_html);
        $this->assertStringNotContainsString('alert', (string) $message->body_html);
        $this->assertSame("Hej\nKommer I?", $message->body);
    }

    public function test_a_gmail_reply_keeps_only_what_was_written_above_the_quote()
    {
        $this->receive(
            subject: 'SV: Utæt radiator',
            messageId: 'a@customer.dk',
            html: '<div dir="ltr">Tirsdag passer fint</div><br><div class="gmail_quote"><div class="gmail_attr">ons. 16. dec. 2026 kl. 12.08 skrev &lt;kontakt@firma.dk&gt;:<br></div><blockquote class="gmail_quote"><p>Kan vi komme tirsdag?</p></blockquote></div>',
            text: "Tirsdag passer fint\n\nons. 16. dec. 2026 kl. 12.08 skrev <kontakt@firma.dk>:\n\n> Kan vi komme tirsdag?\n",
        );

        $message = Message::sole();
        $this->assertSame('Tirsdag passer fint', $message->body);
        $this->assertStringContainsString('Tirsdag passer fint', (string) $message->body_html);
        $this->assertStringNotContainsString('Kan vi komme', (string) $message->body_html);
        $this->assertStringNotContainsString('skrev', (string) $message->body_html);

        // The whole mail is kept aside for "Vis hele mailen", quote and all.
        $this->assertStringContainsString('Kan vi komme tirsdag?', (string) $message->channel_data['original_html']);
    }

    public function test_a_mail_with_nothing_quoted_is_not_stored_twice()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk', html: '<p>Kan I komme?</p>');

        $this->assertArrayNotHasKey('original_html', Message::sole()->channel_data);
    }

    public function test_an_outlook_reply_loses_its_header_and_everything_under_it()
    {
        $this->receive(
            subject: 'SV: Utæt radiator',
            messageId: 'a@customer.dk',
            html: '<div>Ja tak</div><hr><div id="divRplyFwdMsg"><b>Fra:</b> Firma</div><div>Kan vi komme tirsdag?</div>',
        );

        $this->assertStringNotContainsString('Kan vi komme', (string) Message::sole()->body_html);
        $this->assertStringContainsString('Ja tak', (string) Message::sole()->body_html);
    }

    public function test_a_mail_that_is_only_a_quote_is_kept_whole()
    {
        // A bare forward: stripping the quote would leave nothing to read.
        $this->receive(subject: 'VS: Tilbud', messageId: 'a@customer.dk', html: '<blockquote type="cite"><p>Tilbuddet er vedhæftet</p></blockquote>');

        $this->assertStringContainsString('Tilbuddet er vedhæftet', (string) Message::sole()->body_html);
    }

    public function test_a_last_line_ending_in_a_colon_is_not_taken_for_an_attribution()
    {
        $this->receive(subject: 'Aftale', messageId: 'a@customer.dk', text: "Tak for hjælpen\nVi ses, husk at tage med:");

        $this->assertSame("Tak for hjælpen\nVi ses, husk at tage med:", Message::sole()->body);
    }

    public function test_a_senders_date_in_their_own_zone_is_stored_as_the_same_moment()
    {
        // A Danish mail client writes local time with its offset. Stored
        // without converting, 12:09 +0100 became 12:09 in the app's zone —
        // shown an hour late.
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk', date: 'Wed, 16 Dec 2026 12:09:11 +0100');

        $this->assertSame('2026-12-16T11:09:11+00:00', Message::sole()->sent_at->utc()->toIso8601String());
    }

    public function test_a_reply_goes_out_on_the_exchanges_own_chain()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        $user = User::factory()->for($this->corporation)->create();
        $conversation = Conversation::sole();

        $this->actingAs($user)
            ->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Vi kommer tirsdag'])
            ->assertStatus(201);

        $sent = $this->transport->sent[0];
        $this->assertSame('kontakt@firma.dk', $sent->from);
        $this->assertSame('anna@customer.dk', $sent->to);
        $this->assertSame('Utæt radiator', $sent->subject);
        $this->assertSame('a@customer.dk', $sent->inReplyTo);
        $this->assertSame(['a@customer.dk'], $sent->references);

        // Ours is remembered too, so their reply to it threads back here.
        $this->assertTrue(EmailMessageId::where('message_id', $sent->messageId)->exists());
        $this->assertNull($sent->sendingDomain);
    }

    public function test_a_first_email_goes_out_formatted_under_its_own_subject()
    {
        $user = User::factory()->for($this->corporation)->create();

        $this->actingAs($user)->postJson('/api/conversations', [
            'address' => 'anna@customer.dk',
            'body' => 'Hej Anna',
            'bodyHtml' => '<p>Hej <strong>Anna</strong></p><script>x</script>',
            'subject' => '  Inspektion af Vestergade 4 ',
        ])->assertCreated();

        $sent = $this->transport->sent[0];
        $this->assertSame('Inspektion af Vestergade 4', $sent->subject);
        $this->assertStringContainsString('<strong>Anna</strong>', (string) $sent->html);
        $this->assertStringNotContainsString('<script>', (string) $sent->html);

        $message = Message::sole();
        $this->assertSame('Inspektion af Vestergade 4', $message->thread->subject);
        $this->assertNotNull($message->thread->external_key);
        $this->assertStringContainsString('<strong>Anna</strong>', (string) $message->body_html);
    }

    public function test_the_firms_footer_goes_out_under_the_message_but_is_stored_beside_it()
    {
        $this->corporation->update(['email_footer_html' => '<p>Mvh Firma ApS</p>']);
        $user = User::factory()->for($this->corporation)->create();

        $this->actingAs($user)->postJson('/api/conversations', [
            'address' => 'anna@customer.dk',
            'body' => 'Hej Anna',
            'bodyHtml' => '<p>Hej Anna</p>',
            'subject' => 'Besøg',
            'footer' => true,
        ])->assertCreated();

        $sent = $this->transport->sent[0];
        $this->assertStringContainsString('Mvh Firma ApS', (string) $sent->html);
        $this->assertStringContainsString('Mvh Firma ApS', $sent->text);

        // The timeline shows the words; the footer waits behind "Vis hele mailen".
        $message = Message::sole();
        $this->assertStringNotContainsString('Mvh Firma', (string) $message->body_html);
        $this->assertStringContainsString('Mvh Firma ApS', $message->channel_data['footer_html']);
        $this->assertSame('anna@customer.dk', $message->channel_data['to']);
    }

    public function test_a_message_sent_without_the_footer_carries_none()
    {
        $this->corporation->update(['email_footer_html' => '<p>Mvh Firma ApS</p>']);
        $user = User::factory()->for($this->corporation)->create();

        $this->actingAs($user)->postJson('/api/conversations', [
            'address' => 'anna@customer.dk',
            'body' => 'Hej Anna',
            'bodyHtml' => '<p>Hej Anna</p>',
            'subject' => 'Besøg',
            'footer' => false,
        ])->assertCreated();

        $this->assertStringNotContainsString('Mvh Firma', (string) $this->transport->sent[0]->html);
        $this->assertArrayNotHasKey('footer_html', Message::sole()->channel_data);
    }

    public function test_the_full_email_opens_with_its_envelope_and_everything_the_timeline_folded_away()
    {
        $user = User::factory()->for($this->corporation)->create();
        $this->receive(
            subject: 'SV: Utæt radiator',
            messageId: 'a@customer.dk',
            from: 'Anna Larsen <anna@customer.dk>',
            html: '<p>Tirsdag passer fint</p><blockquote type="cite"><p>Kan vi komme tirsdag?</p></blockquote>',
        );
        $message = Message::sole();
        $conversation = Conversation::sole();

        $this->actingAs($user)
            ->getJson("/api/conversations/{$conversation->id}/messages/{$message->id}/original")
            ->assertOk()
            ->assertJsonPath('original.from', 'Anna Larsen <anna@customer.dk>')
            ->assertJsonPath('original.subject', 'SV: Utæt radiator')
            ->assertJsonPath('original.direction', 'inbound')
            ->assertJson(fn ($json) => $json->where('original.html', fn ($html) => str_contains($html, '<blockquote>') && str_contains($html, 'Kan vi komme tirsdag?'))->etc());

        // And the timeline says there is more to open.
        $this->actingAs($user)->getJson("/api/conversations/{$conversation->id}")
            ->assertJsonPath('conversation.messages.0.email.hasMore', true);
    }

    public function test_another_firms_email_cannot_be_opened_in_full()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');
        $message = Message::sole();
        $conversation = Conversation::sole();

        $other = Corporation::factory()->create();
        $stranger = User::factory()->for($other)->create();

        $this->actingAs($stranger)
            ->getJson("/api/conversations/{$conversation->id}/messages/{$message->id}/original")
            ->assertNotFound();
    }

    public function test_a_second_first_email_to_the_same_address_is_its_own_exchange()
    {
        $user = User::factory()->for($this->corporation)->create();

        foreach (['Inspektion', 'Faktura'] as $subject) {
            $this->actingAs($user)->postJson('/api/conversations', [
                'address' => 'anna@customer.dk',
                'body' => 'Hej',
                'subject' => $subject,
            ])->assertCreated();
        }

        $this->assertSame(['Inspektion', 'Faktura'], Thread::query()->orderBy('id')->pluck('subject')->all());
    }

    public function test_a_reply_goes_out_through_the_addresses_own_sending_domain()
    {
        $this->corporation->addresses()->update(['sending_domain' => 'mg.firma.dk']);
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        $user = User::factory()->for($this->corporation)->create();

        $this->actingAs($user)
            ->postJson('/api/conversations/'.Conversation::sole()->id.'/messages', ['body' => 'Vi kommer tirsdag'])
            ->assertStatus(201);

        $sent = $this->transport->sent[0];
        $this->assertSame('kontakt@firma.dk', $sent->from);
        $this->assertSame('mg.firma.dk', $sent->sendingDomain);
    }

    public function test_a_rich_reply_goes_out_in_the_apps_typeface_and_is_stored_as_written()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        $user = User::factory()->for($this->corporation)->create();
        $conversation = Conversation::sole();

        $this->actingAs($user)
            ->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Vi kommer tirsdag', 'bodyHtml' => '<p>Vi kommer <strong>tirsdag</strong></p>'])
            ->assertStatus(201);

        $html = (string) $this->transport->sent[0]->html;
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertStringContainsString("<div style=\"font-family:'Instrument Sans',", $html);
        $this->assertStringContainsString('/fonts/instrument-sans-latin-400-normal.woff2', $html);
        $this->assertStringContainsString('<p>Vi kommer <strong>tirsdag</strong></p>', $html);

        $this->assertSame('<p>Vi kommer <strong>tirsdag</strong></p>', Message::where('direction', 'outbound')->sole()->body_html);
    }

    public function test_a_reply_to_our_own_message_lands_in_the_same_exchange()
    {
        $this->receive(subject: 'Utæt radiator', messageId: 'a@customer.dk');

        $user = User::factory()->for($this->corporation)->create();
        $this->actingAs($user)->postJson(
            '/api/conversations/'.Conversation::sole()->id.'/messages',
            ['body' => 'Vi kommer tirsdag'],
        );

        $ours = $this->transport->sent[0]->messageId;

        $this->receive(subject: 'SV: Utæt radiator', messageId: 'c@customer.dk', inReplyTo: $ours);

        $this->assertSame(1, Thread::count());
        $this->assertSame(3, Message::count());
    }

    public function test_a_display_name_around_the_address_is_still_the_same_person()
    {
        $this->receive(subject: 'One', messageId: 'a@customer.dk', from: 'Anna Larsen <Anna@Customer.DK>');
        $this->receive(subject: 'Two', messageId: 'b@customer.dk', from: 'anna@customer.dk');

        $this->assertSame(1, Customer::count());
        $this->assertSame('anna@customer.dk', Customer::sole()->identities->sole()->value);
    }

    private function receive(
        string $subject,
        string $messageId,
        string $from = 'anna@customer.dk',
        ?string $inReplyTo = null,
        ?string $references = null,
        ?string $html = null,
        ?string $date = null,
        ?string $text = null,
    ): void {
        $adapter = app(ChannelRegistry::class)->for(Channel::Email);

        app(IngestInboundMessage::class)->handle($this->corporation, $adapter, $adapter->receive(array_filter([
            'from' => $from,
            'to' => 'kontakt@firma.dk',
            'subject' => $subject,
            'text' => $text ?? ($html === null ? 'Some words' : null),
            'html' => $html,
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            'references' => $references,
            'date' => $date,
        ], fn ($value) => $value !== null)));
    }
}
