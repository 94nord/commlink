<?php

namespace App\Inbox\Email\Verification;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;

/**
 * Asks Mailgun whether we may send as a firm's domain:
 * `GET /v4/domains/{domain}`.
 *
 * Verified means Mailgun reports the domain `active`. Anything else lists
 * the sending records Mailgun does not yet see as valid, which is exactly
 * what the operator has to pass on to the firm. Only the *sending* records
 * matter: the firm's MX is never pointed at Mailgun (docs/email-plan.md
 * decision 3), so the receiving records are expected to be missing.
 *
 * A domain Mailgun has never heard of is a failure with an instruction, not
 * a shrug — adding it is a one-off step in Mailgun's console.
 */
class MailgunDomainVerifier implements DomainVerifier
{
    public function __construct(
        private readonly Http $http,
        private readonly string $endpoint,
        private readonly ?string $apiKey,
    ) {}

    public function check(string $domain): DomainStatus
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            return DomainStatus::unknown('MAILGUN_API_KEY is not set, so Mailgun cannot be asked.');
        }

        try {
            $response = $this->http
                ->withBasicAuth('api', $this->apiKey)
                ->acceptJson()
                ->get(rtrim($this->endpoint, '/').'/v4/domains/'.rawurlencode($domain));
        } catch (ConnectionException $e) {
            return DomainStatus::unknown("Could not reach Mailgun: {$e->getMessage()}");
        }

        if ($response->notFound()) {
            return new DomainStatus(false, "{$domain} is not added to Mailgun yet (asked at {$this->endpoint}). Add it as a sending domain in the Mailgun console — in the region MAILGUN_ENDPOINT points at — then re-run.");
        }

        if (! $response->successful()) {
            return DomainStatus::unknown("Mailgun answered {$response->status()}.");
        }

        if ($response->json('domain.state') === 'active') {
            return new DomainStatus(true, 'Mailgun reports the domain active.');
        }

        $missing = collect($response->json('sending_dns_records') ?? [])
            ->reject(fn (array $record) => ($record['valid'] ?? null) === 'valid')
            ->map(fn (array $record) => sprintf(
                '%s %s → %s',
                $record['record_type'] ?? '?',
                $record['name'] ?? '?',
                $record['value'] ?? '?',
            ))
            ->values()
            ->all();

        $detail = $missing === []
            ? 'Mailgun has not marked the domain active yet; DNS can take a while to be seen.'
            : "The firm still has to add these DNS records:\n    ".implode("\n    ", $missing);

        return new DomainStatus(false, $detail);
    }
}
