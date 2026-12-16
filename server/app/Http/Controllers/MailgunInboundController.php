<?php

namespace App\Http\Controllers;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Inbox\Email\Verification\IngestAddresses;
use App\Models\CorporationAddress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mail arriving through Mailgun's catch-all route, already signature-checked
 * (VerifyMailgunSignature).
 *
 * The only file that knows Mailgun's field names: it translates them into
 * the provider-neutral payload `EmailChannelAdapter::receive()` takes, so a
 * provider swap is one controller (CLAUDE.md). In order:
 *
 * 1. The firm is found by `recipient` — the envelope address Mailgun
 *    delivered to, which after a forward is the ingest alias; `To:` still
 *    names the firm's public address and is not used (docs/email-plan.md
 *    decision 3).
 * 2. A forwarding test is taken out and judged, and never ingested
 *    (decision 13). Before the spam drop, because "marked as spam" is one of
 *    the things the test reports.
 * 3. Spam as Mailgun flags it is dropped (docs/product.md).
 * 4. A firm switched off for email swallows the mail silently (decision 4).
 *
 * Answers: 200 for anything handled or deliberately dropped; 406 — the one
 * code that stops Mailgun retrying — for mail that can never be handled (no
 * sender, nobody it belongs to). Anything that throws is a 500, and Mailgun
 * retries it.
 */
class MailgunInboundController extends Controller
{
    public function __invoke(
        Request $request,
        string $token,
        ChannelRegistry $channels,
        IngestInboundMessage $ingest,
        IngestAddresses $ingestAddresses,
        ForwardingCheck $forwardingCheck,
    ): Response {
        $expected = (string) config('inbox.email.webhook_token');

        abort_if($expected === '' || ! hash_equals($expected, $token), 404);

        $from = (string) $request->input('from', $request->input('sender', ''));
        $recipients = (string) $request->input('recipient', '');

        if (trim($from) === '' || trim($recipients) === '') {
            return response('', 406);
        }

        $headers = $this->headers($request);
        $address = $this->addressFor($recipients, $ingestAddresses);

        $payload = [
            'from' => $from,
            'to' => $headers['to'] ?? null,
            'subject' => $request->input('subject', $headers['subject'] ?? null),
            'message_id' => $headers['message-id'] ?? null,
            'in_reply_to' => $headers['in-reply-to'] ?? null,
            'references' => $headers['references'] ?? null,
            'date' => $this->dateIn($headers['date'] ?? null),
            'cc' => $headers['cc'] ?? null,
            'headers' => $headers,
            'spam' => strcasecmp($headers['x-mailgun-sflag'] ?? '', 'yes') === 0,
        ];

        if ($forwardingCheck->intercept($payload, $address)) {
            return response()->noContent();
        }

        if ($payload['spam']) {
            Log::info('Inbound email dropped: flagged as spam by Mailgun', [
                'recipient' => $recipients,
                'message_id' => $payload['message_id'],
            ]);

            return response()->noContent();
        }

        if ($address === null) {
            return response('', 406);
        }

        $corporation = $address->corporation;

        if (! $corporation->hasModule(AddressType::Email->module())) {
            return response()->noContent();
        }

        $adapter = $channels->for(Channel::Email);

        // What the person actually wrote, without the quoted chain under it,
        // when Mailgun could tell; the full plain part otherwise, and kept
        // either way.
        $stripped = trim((string) $request->input('stripped-text', ''));
        $plain = $request->input('body-plain');

        try {
            $inbound = $adapter->receive([
                ...$payload,
                'to' => $address->value,
                'text' => $stripped !== '' ? $stripped : $plain,
                // Mailgun's own quote-stripped HTML when it made one; the
                // adapter strips the common quote shapes either way.
                'html' => trim((string) $request->input('stripped-html', '')) !== ''
                    ? $request->input('stripped-html')
                    : $request->input('body-html'),
                // The mail as it came, quoted chain and signature included,
                // for "Vis hele mailen".
                'original_html' => $request->input('body-html'),
                'body_plain' => $plain,
            ]);
        } catch (InvalidArgumentException) {
            // A sender address that is not an address: nobody to answer.
            return response('', 406);
        }

        $ingest->handle($corporation, $adapter, $inbound);

        return response()->noContent();
    }

    /**
     * `message-headers` is a JSON list of `[name, value]` pairs. Keyed here
     * by lowercased name, first occurrence winning — the topmost header is
     * the one closest to the sender's intent for the ones we read.
     *
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $decoded = json_decode((string) $request->input('message-headers', '[]'), true);
        $headers = [];

        foreach (is_array($decoded) ? $decoded : [] as $pair) {
            if (is_array($pair) && isset($pair[0], $pair[1]) && is_string($pair[0]) && is_string($pair[1])) {
                $headers[strtolower($pair[0])] ??= $pair[1];
            }
        }

        return $headers;
    }

    /**
     * The sender's `Date:`, if it is one. A mangled date is not a reason to
     * lose the mail — the adapter falls back to now.
     */
    private function dateIn(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($date)->toIso8601String();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Mailgun names the recipient the route matched; with several of ours
     * on one message it can be a list, and the first that is ours wins.
     */
    private function addressFor(string $recipients, IngestAddresses $ingestAddresses): ?CorporationAddress
    {
        foreach (explode(',', $recipients) as $recipient) {
            $address = $ingestAddresses->resolve(trim($recipient));

            if ($address !== null) {
                return $address;
            }
        }

        return null;
    }
}
