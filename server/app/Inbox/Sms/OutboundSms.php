<?php

namespace App\Inbox\Sms;

/**
 * One text on its way out, after the adapter has worked out everything the
 * transport should not have to: which of the firm's numbers it comes from,
 * and which firm to book it against.
 *
 * The mirror of `App\Inbox\Email\OutboundEmail`, and for the same reason: a
 * value object means the next thing a provider wants — an idempotency key, a
 * validity window — is a new property rather than a change to every
 * transport's signature.
 */
final class OutboundSms
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $body,
        /**
         * A stable per-firm reference the provider echoes back in its
         * delivery reports. It is what lets the provider's own usage report
         * be reconciled against ours — see "Grouping usage per firm" in
         * docs/sinch-plan.md. Opaque and free of anything personal.
         */
        public readonly ?string $reference = null,
    ) {}
}
