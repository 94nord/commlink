<?php

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\MessageDirection;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Inbox\Email\Verification\IngestAddresses;
use App\Models\CorporationAddress;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Dev-only routes
|--------------------------------------------------------------------------
|
| Loaded exclusively in the local environment (see routes/web.php) — never
| testing, never prod. They let `devtools/` fake a customer texting or
| emailing in without a real provider, and glance at what a reply would
| have put on the wire. No auth: the environment gate is the fence, same as
| routes/testing.php's `_test/*`.
|
*/

/**
 * Every address a devtools user might pick, so the UI can offer a real
 * picker instead of asking for raw ids.
 */
Route::get('_dev/addresses', function () {
    return CorporationAddress::with('corporation')
        ->orderBy('corporation_id')
        ->get()
        ->map(fn (CorporationAddress $address) => [
            'id' => $address->id,
            'corporationName' => $address->corporation->name,
            'addressType' => $address->address_type->value,
            'value' => $address->value,
        ]);
});

/**
 * Pretend a customer texted in, with or without pictures. Same pipeline as
 * `_test/inbound-sms` — only `to` is required here, not nullable: a dev box
 * can hold more than one corporation, so devtools always names the address
 * explicitly rather than relying on "the only one in the database".
 *
 * Attach files and it is an MMS instead. They are staged on the storage disk
 * and handed to the adapter as a plain `media` list, so the real media path
 * runs: the adapter's filtering, then the ingest fetching each url back down
 * and filing it as a `MessageAttachment`. Which is the only way to see any of
 * it on a Danish number — the carriers strip media long before a provider
 * sees it, so a real picture never arrives (see slice 7 of
 * docs/inbox-plan.md).
 *
 * The staged url has to be fetchable from inside the container doing the
 * fetching, which rules out anything pointing at the host: a presigned link
 * to the storage disk (MinIO in dev) is signed for exactly this one file,
 * expires on its own, and needs no dev route serving files back out.
 */
Route::post('_dev/inbound-sms', function (Request $request, ChannelRegistry $channels, IngestInboundMessage $ingest) {
    $validated = $request->validate([
        'to' => ['required', 'string'],
        'from' => ['required', 'string'],
        // A picture may arrive with nothing written on it.
        'body' => ['required_without:media', 'nullable', 'string'],
        'media' => ['nullable', 'array', 'max:10'],
        'media.*' => ['file', 'image', 'max:10240'],
    ]);

    $adapter = $channels->for(Channel::Sms);

    $address = CorporationAddress::where('address_type', AddressType::Phone)
        ->where('value', $adapter->normalizeAddress($validated['to']))
        ->firstOrFail();

    $media = [];
    $staged = [];

    foreach (array_values($request->file('media') ?? []) as $file) {
        $path = 'dev-media/'.bin2hex(random_bytes(16)).'.'.$file->extension();

        Storage::put($path, $file->get());
        $staged[] = $path;

        $media[] = [
            'url' => Storage::temporaryUrl($path, now()->addMinutes(5)),
            'contentType' => $file->getMimeType(),
        ];
    }

    try {
        $ingest->handle($address->corporation, $adapter, $adapter->receive([
            'from' => $validated['from'],
            'to' => $address->value,
            'body' => $validated['body'] ?? '',
            'provider_id' => 'SMdev'.bin2hex(random_bytes(8)),
            'media' => $media,
        ]));
    } finally {
        // The ingest has copied down whatever it could fetch, so the staged
        // originals are litter the moment it returns.
        Storage::delete($staged);
    }

    return response()->noContent();
});

/**
 * Pretend a customer emailed in. Same pipeline as `_test/inbound-email`,
 * `to` required for the same reason as above.
 */
Route::post('_dev/inbound-email', function (Request $request, ChannelRegistry $channels, IngestInboundMessage $ingest, IngestAddresses $ingestAddresses, ForwardingCheck $forwardingCheck) {
    $validated = $request->validate([
        'to' => ['required', 'string'],
        'from' => ['required', 'string'],
        'subject' => ['nullable', 'string'],
        'text' => ['nullable', 'string'],
        // Optional, for playing a forward by hand: the ingest alias it was
        // delivered to, and what the forwarding check reads.
        'recipient' => ['nullable', 'string'],
        'message_id' => ['nullable', 'string'],
        'headers' => ['nullable', 'array'],
        'spam' => ['nullable', 'boolean'],
    ]);

    $adapter = $channels->for(Channel::Email);

    $address = $ingestAddresses->resolve($validated['recipient'] ?? $validated['to']);

    if ($forwardingCheck->intercept($validated, $address)) {
        return response()->noContent();
    }

    abort_if($address === null, 404);

    $ingest->handle($address->corporation, $adapter, $adapter->receive([
        'from' => $validated['from'],
        'to' => $address->value,
        'subject' => $validated['subject'] ?? null,
        'text' => $validated['text'] ?? null,
        'message_id' => $validated['message_id'] ?? bin2hex(random_bytes(8)).'@dev.invalid',
        // An `Auto-Submitted` header here plays an out-of-office.
        'headers' => $validated['headers'] ?? [],
    ]));

    return response()->noContent();
});

/**
 * What a reply would have put on the wire — SMS only. Email needs no
 * equivalent: dev outbound already lands in Mailpit.
 *
 * No new storage: SmsChannelAdapter::send() already writes
 * {from, to, provider_id} into channel_data on every outbound message.
 */
Route::get('_dev/outbound', function () {
    return Message::where('channel', Channel::Sms)
        ->where('direction', MessageDirection::Outbound)
        ->latest('sent_at')
        ->limit(50)
        ->get()
        ->map(fn (Message $message) => [
            'id' => $message->id,
            'from' => $message->channel_data['from'] ?? null,
            'to' => $message->channel_data['to'] ?? null,
            'body' => $message->body,
            'providerId' => $message->channel_data['provider_id'] ?? null,
            'sentAt' => $message->sent_at,
        ]);
});
