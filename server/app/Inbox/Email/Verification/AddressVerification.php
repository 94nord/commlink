<?php

namespace App\Inbox\Email\Verification;

use App\Models\CorporationAddress;
use App\Support\EventRecorder;

/**
 * The one rule for when a mailbox may send: both directions proved
 * (`docs/email-plan.md` decision 13).
 *
 * `verified_at` is what the rest of the app reads — `ChannelAvailability`
 * will not offer an address without it — so this is the only place that
 * derives it from the two halves. Run after either half changes.
 */
class AddressVerification
{
    /**
     * @param  list<string>  $failures  Why the check that just ran failed, if it did.
     */
    public function settle(CorporationAddress $address, array $failures = []): void
    {
        $proved = $address->dns_verified_at !== null && $address->forwarding_verified_at !== null;
        $wasVerified = $address->verified_at !== null;

        $address->verified_at = $proved ? ($address->verified_at ?? now()) : null;
        $address->save();

        if ($failures !== []) {
            EventRecorder::record(
                $address->corporation,
                'corporation.address_verification_failed',
                subject: $address,
                payload: ['value' => $address->value, 'failures' => $failures],
            );
        }

        if ($proved && ! $wasVerified) {
            EventRecorder::record(
                $address->corporation,
                'corporation.address_verified',
                subject: $address,
                payload: ['value' => $address->value],
            );
        }
    }

    /**
     * What still stands between this address and sending, for the operator.
     *
     * @return list<string>
     */
    public function missing(CorporationAddress $address): array
    {
        return array_values(array_filter([
            $address->dns_verified_at === null ? 'sending domain not verified' : null,
            $address->forwarding_verified_at === null ? 'forwarding not proved' : null,
        ]));
    }
}
