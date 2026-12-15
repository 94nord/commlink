<?php

namespace App\Inbox\Email\Verification;

/**
 * What a domain check found. `verified` is null when the verifier cannot
 * tell at all — which is different from a domain that fails.
 */
final class DomainStatus
{
    public function __construct(
        public readonly ?bool $verified,
        /** For the operator: what was found, or what to do. */
        public readonly string $detail,
    ) {}

    public static function unknown(string $detail): self
    {
        return new self(null, $detail);
    }
}
