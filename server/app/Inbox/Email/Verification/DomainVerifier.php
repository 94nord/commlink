<?php

namespace App\Inbox\Email\Verification;

/**
 * The sending half of proving a mailbox: may we send as this domain?
 *
 * Answered by whoever signs our outbound mail — the provider's domain API,
 * once it is wired up. Until then `ManualDomainVerifier` honestly says it
 * cannot tell, and an operator who has looked stamps it by hand.
 */
interface DomainVerifier
{
    public function check(string $domain): DomainStatus;
}
