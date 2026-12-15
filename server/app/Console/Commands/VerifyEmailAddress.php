<?php

namespace App\Console\Commands;

use App\Enums\AddressType;
use App\Inbox\Email\Verification\AddressVerification;
use App\Inbox\Email\Verification\DomainVerifier;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Inbox\Email\Verification\ForwardingFailure;
use App\Inbox\Email\Verification\IngestAddresses;
use App\Models\CorporationAddress;
use App\Support\EventRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use InvalidArgumentException;

/**
 * Prove a firm's mailbox in both directions before anything sends from it
 * (`docs/email-plan.md` decision 13).
 *
 * Sending: the domain is authenticated for us. Receiving: a test mail sent
 * to the public address comes back through the firm's forward to its ingest
 * address, intact. The address becomes usable only when both hold, and a
 * re-run that fails takes that away again.
 *
 * The round trip is asynchronous — the test is judged by the inbound path
 * whenever it arrives — so this waits a while and then reports; `--status`
 * looks again later without sending a new test.
 */
class VerifyEmailAddress extends Command
{
    /**
     * @var string
     */
    protected $signature = 'app:verify-email-address
        {address : The firm\'s public address, e.g. booking@firma.dk}
        {--dns-verified : The sending domain has been checked by hand in the provider\'s console}
        {--wait=120 : Seconds to wait for the test mail to come back}
        {--status : Report what has been proved so far, without sending a new test}';

    /**
     * @var string
     */
    protected $description = 'Prove a firm\'s mailbox can send and that its forwarding reaches us intact';

    public function handle(
        IngestAddresses $ingest,
        DomainVerifier $domains,
        ForwardingCheck $forwarding,
        AddressVerification $verification,
    ): int {
        try {
            $value = AddressType::Email->normalize((string) $this->argument('address'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $address = CorporationAddress::where('address_type', AddressType::Email)
            ->where('value', $value)
            ->first();

        if ($address === null) {
            $this->error("{$value} is not attached to any firm. Attach it first: app:attach-address --type=email");

            return self::FAILURE;
        }

        if ($address->inbound_alias === null) {
            $address->update(['inbound_alias' => $ingest->mintAlias()]);
        }

        $this->line("{$value} ({$address->corporation->name})");
        $this->line('  Forwards to: '.$ingest->for($address));
        $this->newLine();

        $this->checkDomain($address, $domains, $verification);

        if (! $this->option('status')) {
            $this->runForwardingCheck($address, $forwarding);
        }

        $this->reportForwarding($address->refresh());
        $this->newLine();

        $address->refresh();

        if ($address->verified_at !== null) {
            $this->info("{$value} is proved in both directions and can send.");

            return self::SUCCESS;
        }

        $this->error("{$value} cannot send yet: ".implode(', ', $verification->missing($address)).'.');

        return self::FAILURE;
    }

    private function checkDomain(CorporationAddress $address, DomainVerifier $domains, AddressVerification $verification): void
    {
        // The domain that actually sends — `mg.firma.dk` when the firm was
        // set up that way, otherwise the address's own.
        $domain = $address->sendingDomain();

        if ($this->option('dns-verified')) {
            $address->dns_verified_at ??= now();
            $verification->settle($address);

            EventRecorder::record(
                $address->corporation,
                'corporation.address_dns_stamped',
                subject: $address,
                payload: ['value' => $address->value],
            );

            $this->line("Sending domain: {$domain} marked verified by hand.");

            return;
        }

        $status = $domains->check($domain);

        if ($status->verified === true) {
            $address->dns_verified_at ??= now();
            $verification->settle($address);
            $this->line("Sending domain: {$domain} verified.");

            return;
        }

        if ($status->verified === false) {
            $address->dns_verified_at = null;
            $verification->settle($address, ['dns_unverified']);
            $this->warn("Sending domain: {$domain} NOT verified. {$status->detail}");

            return;
        }

        // Cannot tell: whatever was proved before stands.
        $state = $address->dns_verified_at === null ? 'not yet verified' : 'verified earlier';
        $this->line("Sending domain: {$domain} {$state}. {$status->detail}");
    }

    private function runForwardingCheck(CorporationAddress $address, ForwardingCheck $forwarding): void
    {
        $forwarding->start($address);

        $wait = max(0, (int) $this->option('wait'));
        $this->line("Test mail sent to {$address->value}. Waiting up to {$wait}s for it to come back…");

        $deadline = now()->addSeconds($wait);

        while (now()->lt($deadline) && $address->refresh()->forwarding_check_result === null) {
            Sleep::for(5)->seconds();
        }
    }

    private function reportForwarding(CorporationAddress $address): void
    {
        $result = $address->forwarding_check_result;

        if ($address->forwarding_check_sent_at === null) {
            $this->line('Forwarding: no test sent yet.');

            return;
        }

        if ($result === null) {
            $this->warn('Forwarding: the test sent '.$address->forwarding_check_sent_at->diffForHumans().' has not arrived.');
            $this->line('  Most often: the forward is not set up yet, Microsoft 365 blocks external');
            $this->line('  forwarding (the admin must allow it), or the test is in the firm\'s quarantine.');
            $this->line("  Look again later: app:verify-email-address {$address->value} --status");

            return;
        }

        if ($result === []) {
            $this->line('Forwarding: the test came back intact.');

            return;
        }

        $this->warn('Forwarding: the test came back, but wrong:');

        foreach ($result as $failure) {
            $this->line('  - '.(ForwardingFailure::tryFrom($failure)?->explanation() ?? $failure));
        }
    }
}
