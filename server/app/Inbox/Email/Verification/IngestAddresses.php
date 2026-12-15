<?php

namespace App\Inbox\Email\Verification;

use App\Enums\AddressType;
use App\Models\CorporationAddress;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Where a firm's mail actually arrives, and how to find the firm from it.
 *
 * A firm keeps its own mailbox and forwards it to an ingest address of ours
 * (`docs/email-plan.md` decision 3). After a forward the `To:` header still
 * names the firm's public address, so inbound is routed by the envelope
 * recipient — the address the provider actually delivered to — never by
 * `To:`. That recipient is either one of our ingest aliases or, for a firm
 * on the subdomain variant, the public address itself; both resolve here.
 */
class IngestAddresses
{
    /**
     * A fresh alias: 64 random bits, lowercase hex. Never derived from the
     * firm's name — a guessable ingest address is an open door into its
     * inbox.
     */
    public function mintAlias(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function domain(): string
    {
        return Str::lower((string) config('inbox.email.ingest_domain'));
    }

    /**
     * The address the firm should forward its mailbox to, if it has one.
     */
    public function for(CorporationAddress $address): ?string
    {
        return $address->inbound_alias === null
            ? null
            : $address->inbound_alias.'@'.$this->domain();
    }

    /**
     * The firm's address a message delivered to this recipient belongs to.
     */
    public function resolve(string $recipient): ?CorporationAddress
    {
        try {
            $recipient = AddressType::Email->normalize($recipient);
        } catch (InvalidArgumentException) {
            return null;
        }

        $query = CorporationAddress::where('address_type', AddressType::Email);

        if (Str::after($recipient, '@') === $this->domain()) {
            return $query->where('inbound_alias', Str::before($recipient, '@'))->first();
        }

        return $query->where('value', $recipient)->first();
    }
}
