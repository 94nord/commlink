<?php

namespace App\Inbox\Email\Verification;

use App\Enums\AddressType;
use App\Inbox\Email\OutboundEmail;
use App\Inbox\Email\Transport\EmailTransport;
use App\Models\CorporationAddress;
use App\Support\EventRecorder;
use InvalidArgumentException;

/**
 * The receiving half of proving a mailbox: a round trip through the firm's
 * own forwarding (`docs/email-plan.md` decision 13).
 *
 * We mail the firm's public address a test carrying a one-off token in
 * three places — a header, the `Message-ID` and the subject. The firm's
 * forward should deliver it to the address's ingest alias unchanged. When it
 * arrives, `intercept()` takes it out of the inbound path *before* ingest (a
 * test is never a conversation) and judges it: arriving is not enough if the
 * forward rewrote what routing and threading depend on.
 *
 * Three copies of the token so a mangled forward is still recognised as the
 * test and reported as mangled, rather than ingested as a stranger's mail.
 */
class ForwardingCheck
{
    public const HEADER = 'X-Commlink-Forwarding-Check';

    private const MARK = 'fwdcheck-';

    public function __construct(
        private readonly EmailTransport $transport,
        private readonly IngestAddresses $ingest,
        private readonly AddressVerification $verification,
    ) {}

    public function sender(): string
    {
        return config('inbox.email.forwarding_check_sender')
            ?: 'forwarding-check@'.$this->ingest->domain();
    }

    /**
     * Send a fresh test. Any earlier one still in flight is forgotten: its
     * token no longer matches, so if it turns up late it is dropped unjudged.
     */
    public function start(CorporationAddress $address): void
    {
        $token = bin2hex(random_bytes(16));

        $address->update([
            'forwarding_check_token' => $token,
            'forwarding_check_sent_at' => now(),
            'forwarding_check_result' => null,
        ]);

        $this->transport->send(new OutboundEmail(
            from: $this->sender(),
            to: $address->value,
            subject: 'Commlink: test af videresendelse ('.self::MARK.$token.')',
            text: "Dette er en automatisk test fra Commlink af, at mails til {$address->value} "
                ."bliver videresendt korrekt. Den kan ignoreres og slettes.\n",
            html: null,
            messageId: $this->messageIdFor($token),
            headers: [self::HEADER => $token],
        ));

        EventRecorder::record(
            $address->corporation,
            'corporation.address_forwarding_check_sent',
            subject: $address,
            payload: ['value' => $address->value],
        );
    }

    /**
     * Take a forwarding test out of the inbound path.
     *
     * Returns true when the message was a test — judged now, or a duplicate
     * or stale one dropped — and must not be ingested; false for everything
     * else, which carries on to ingest as normal.
     *
     * The payload is the provider-neutral inbound shape plus two optional
     * keys only this check reads: `headers` (name => value) and `spam`
     * (whether the provider flagged it). The webhook controller fills them
     * in from whatever its provider calls them.
     *
     * @param  array<string, mixed>  $payload
     * @param  CorporationAddress|null  $deliveredTo  Whose ingest address it reached, if anyone's.
     */
    public function intercept(array $payload, ?CorporationAddress $deliveredTo): bool
    {
        $token = $this->tokenIn($payload);

        if ($token === null) {
            return false;
        }

        $address = CorporationAddress::where('forwarding_check_token', $token)->first();

        // A test we are no longer waiting for — superseded by a newer one,
        // or a second copy of one already judged. Still a test, so still
        // not a conversation.
        if ($address === null || $address->forwarding_check_result !== null) {
            return true;
        }

        $failures = array_map(
            fn (ForwardingFailure $failure) => $failure->value,
            $this->judge($payload, $token, $address, $deliveredTo),
        );

        $address->forwarding_check_result = $failures;
        $address->forwarding_verified_at = $failures === [] ? now() : null;

        $this->verification->settle($address, $failures);

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<ForwardingFailure>
     */
    private function judge(array $payload, string $token, CorporationAddress $address, ?CorporationAddress $deliveredTo): array
    {
        $failures = [];

        if ($deliveredTo?->getKey() !== $address->getKey()) {
            $failures[] = ForwardingFailure::WrongIngestAddress;
        }

        if ($this->addressIn((string) ($payload['from'] ?? '')) !== $this->addressIn($this->sender())) {
            $failures[] = ForwardingFailure::FromRewritten;
        }

        if ($this->bareId($payload['message_id'] ?? null) !== $this->messageIdFor($token)) {
            $failures[] = ForwardingFailure::MessageIdReplaced;
        }

        if ($this->header($payload, self::HEADER) !== $token) {
            $failures[] = ForwardingFailure::HeaderStripped;
        }

        if (filter_var($payload['spam'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $failures[] = ForwardingFailure::MarkedAsSpam;
        }

        return $failures;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function tokenIn(array $payload): ?string
    {
        // The header carries the bare token; the other two carry it behind
        // the mark, so a header that was stripped still leaves it findable.
        $header = $this->header($payload, self::HEADER);

        if ($header !== null && preg_match('/^[a-f0-9]{32}$/', $header) === 1) {
            return $header;
        }

        foreach ([$payload['message_id'] ?? null, $payload['subject'] ?? null] as $candidate) {
            if (is_string($candidate) && preg_match('/'.self::MARK.'([a-f0-9]{32})/', $candidate, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    private function messageIdFor(string $token): string
    {
        return self::MARK.$token.'@'.$this->ingest->domain();
    }

    /**
     * Header names are case-insensitive on the wire, and providers do not
     * agree on how they spell them.
     *
     * @param  array<string, mixed>  $payload
     */
    private function header(array $payload, string $name): ?string
    {
        foreach ((array) ($payload['headers'] ?? []) as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($value) ? reset($value) : $value;

                return is_string($value) ? trim($value) : null;
            }
        }

        return null;
    }

    private function bareId(mixed $value): ?string
    {
        return is_string($value) ? trim($value, " \t\n\r<>") : null;
    }

    private function addressIn(string $from): ?string
    {
        if (preg_match('/<([^>]+)>/', $from, $matches) === 1) {
            $from = $matches[1];
        }

        try {
            return AddressType::Email->normalize($from);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
