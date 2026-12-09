<?php

namespace App\Inbox\Sms;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Inbox\CanonicalInbound;
use App\Inbox\Contracts\ChannelAdapter;
use App\Inbox\Contracts\ChannelCapabilities;
use App\Inbox\Sms\Transport\SmsTransport;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * SMS. Every SMS-shaped assumption in the system is meant to be in this file:
 * phone numbers as addresses, and the fact that a number is a single unbroken
 * conversation with no threads inside it.
 *
 * What is deliberately *not* here is any one provider's vocabulary. The
 * payload `receive()` takes is a flat, neutral shape, and translating a
 * provider's own field names into it is the webhook controller's job and
 * nobody else's — which is what makes swapping providers a one-controller
 * change rather than an adapter rewrite.
 */
class SmsChannelAdapter implements ChannelAdapter
{
    public function __construct(private readonly SmsTransport $transport) {}

    public function channel(): Channel
    {
        return Channel::Sms;
    }

    public function addressType(): AddressType
    {
        return AddressType::Phone;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            // A number is one conversation. There is nothing to thread by.
            threadsByKey: false,
            // What a provider will accept in a single send, across
            // concatenated segments.
            maxBodyLength: 1600,
            // Inbound only: a picture texted to the firm is kept and shown.
            // Sending one back is not wired up.
            supportsAttachments: true,
        );
    }

    public function normalizeAddress(string $address): string
    {
        // Canonical form belongs to the address space, not the transport —
        // MMS to this same number has to agree with us, or one person ends
        // up as two identities.
        return $this->addressType()->normalize($address);
    }

    /**
     * @param  array<string, mixed>  $payload  the neutral inbound shape:
     *                                         from, to, body, sent_at,
     *                                         provider_id, media[]
     */
    public function receive(array $payload): CanonicalInbound
    {
        return new CanonicalInbound(
            address: $this->normalizeAddress((string) ($payload['from'] ?? '')),
            body: (string) ($payload['body'] ?? ''),
            // Not every provider reports when the handset sent it — some
            // only say when they themselves received it — so arrival stands
            // in whenever the real send time is missing.
            sentAt: isset($payload['sent_at'])
                ? CarbonImmutable::parse((string) $payload['sent_at'])
                : CarbonImmutable::now(),
            threadKey: null,
            channelData: array_filter([
                'from' => $payload['from'] ?? null,
                'to' => $payload['to'] ?? null,
                'provider_id' => $payload['provider_id'] ?? null,
            ], fn ($value) => $value !== null),
            attachments: $this->pictures($payload['media'] ?? []),
        );
    }

    /**
     * Only pictures are kept. A vCard or an audio clip can arrive the same
     * way but has nowhere to go yet, and a message carrying nothing except
     * one of those still lands as text.
     *
     * How a provider numbers or nests its media is its own business and is
     * unpacked before it gets here; what arrives is a plain list.
     *
     * @return list<array{url: string, contentType: string}>
     */
    private function pictures(mixed $media): array
    {
        if (! is_array($media)) {
            return [];
        }

        $pictures = [];

        foreach ($media as $item) {
            if (! is_array($item)) {
                continue;
            }

            $url = $item['url'] ?? null;
            $contentType = $item['contentType'] ?? null;

            if ($url === null || $contentType === null || ! str_starts_with((string) $contentType, 'image/')) {
                continue;
            }

            $pictures[] = ['url' => (string) $url, 'contentType' => (string) $contentType];
        }

        return $pictures;
    }

    public function send(Message $message): array
    {
        // The firm's primary number. Once a thread records the address it
        // was started on, that binding wins over the primary — an exchange
        // already under way must not change the number it comes from.
        $from = $message->corporation->primaryAddress(AddressType::Phone)?->value;

        if ($from === null) {
            throw ValidationException::withMessages([
                'body' => __('inbox.no_sms_number'),
            ]);
        }

        $to = $message->thread->identity->value;

        $providerId = $this->transport->send(new OutboundSms(
            from: $from,
            to: $to,
            body: $message->body,
            // Stable, opaque, and carrying nothing personal: this is what
            // ties a provider's own usage report back to the firm we billed
            // it to. See "Grouping usage per firm" in docs/sinch-plan.md.
            reference: 'corp-'.$message->corporation_id,
        ));

        return array_filter([
            'from' => $from,
            'to' => $to,
            'provider_id' => $providerId,
        ], fn ($value) => $value !== null);
    }
}
