<?php

namespace App\Inbox\Email\Verification;

/**
 * No provider to ask yet, so no answer — and no pretend one either. The
 * operator checks the provider's console and passes `--dns-verified`.
 */
class ManualDomainVerifier implements DomainVerifier
{
    public function check(string $domain): DomainStatus
    {
        return DomainStatus::unknown(
            "Cannot check {$domain} automatically yet. Confirm DKIM and SPF are verified in the provider's console, then re-run with --dns-verified."
        );
    }
}
