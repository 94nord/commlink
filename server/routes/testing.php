<?php

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\CustomerKind;
use App\Enums\InvitationStatus;
use App\Enums\Module;
use App\Inbox\Actions\IngestInboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Email\Verification\ForwardingCheck;
use App\Inbox\Email\Verification\IngestAddresses;
use App\Invitations\Booking\RecipientBooking;
use App\Invitations\Drafts\SaveDraft;
use App\Invitations\Sending\SendInvitation;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\CorporationAddress;
use App\Models\UploadLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Test-only routes
|--------------------------------------------------------------------------
|
| Loaded exclusively in the testing environment (see routes/web.php). They
| let browser-level E2E tests reset and seed backend state over HTTP, so the
| Node toolchain needs no database driver.
|
*/

Route::post('_test/reset', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);

    return response()->noContent();
});

Route::post('_test/seed', function (Request $request) {
    $validated = $request->validate([
        'corporation' => ['required', 'string', 'max:255'],
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'email', 'max:255'],
        'password' => ['required', 'string'],
        'sms_number' => ['nullable', 'string'],
        'sms_module' => ['nullable', 'boolean'],
        'email_module' => ['nullable', 'boolean'],
        'email_address' => ['nullable', 'string'],
    ]);

    $corporation = Corporation::create(['name' => $validated['corporation']]);

    // The inbox needs a number to send from *and* the module switched on;
    // give every seeded firm both so tests never have to think about it.
    // A test that wants the switched-off states asks for them explicitly.
    $address = $corporation->addresses()->create([
        'address_type' => AddressType::Phone,
        'value' => $validated['sms_number'] ?? '+4533221100',
        'is_primary' => true,
        'verified_at' => now(),
    ]);

    if ($validated['sms_module'] ?? true) {
        $corporation->modules()->create(['module' => Module::Sms]);
    }

    // An email address, verified, so a test that wants the channel only has
    // to switch the module on. The module itself stays *off* by default:
    // the seeded firm is an SMS firm, and tests that assert on "a firm with
    // no email channel" have to keep meaning that.
    $corporation->addresses()->create([
        'address_type' => AddressType::Email,
        'value' => $validated['email_address'] ?? 'kontakt@firma.test',
        'is_primary' => true,
        'verified_at' => now(),
    ]);

    if ($validated['email_module'] ?? false) {
        $corporation->modules()->create(['module' => Module::Email]);
    }

    $user = $corporation->users()->forceCreate([
        'name' => $validated['name'],
        'email' => $validated['email'],
        'email_verified_at' => now(),
        'password' => $validated['password'],
    ]);

    // S2: a corporation always has at least one staff member — the founder,
    // who is the admin and can log in (so the E2E user sees admin surfaces).
    $staff = $corporation->staff()->create([
        'user_id' => $user->id,
        'name' => $validated['name'],
        'email' => $validated['email'],
        'is_admin' => true,
        'is_founder' => true,
    ]);

    return response()->json([
        'corporation_id' => $corporation->id,
        'user_id' => $user->id,
        'staff_id' => $staff->id,
        'sms_number' => $address->value,
    ]);
});

/**
 * A customer, for tests that need somebody to link a conversation to.
 */
Route::post('_test/customer', function (Request $request) {
    $validated = $request->validate([
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'email', 'max:255'],
    ]);

    $customer = Corporation::firstOrFail()->customers()->create([
        'kind' => CustomerKind::Person,
        'name' => $validated['name'],
    ]);

    // An email is an address like any other now, so it is an identity.
    $customer->identities()->create([
        'corporation_id' => $customer->corporation_id,
        'address_type' => AddressType::Email,
        'value' => mb_strtolower(trim($validated['email'])),
    ]);

    return response()->json(['customer_id' => $customer->id]);
});

/**
 * Pretend a customer texted in.
 *
 * The real inbound pipeline — the SMS adapter and the same ingest a webhook
 * would use — reached without a provider. Right now it is the only way in at
 * all: the Sinch webhook arrives in slice 3 of docs/sinch-plan.md.
 */
Route::post('_test/inbound-sms', function (Request $request, ChannelRegistry $channels, IngestInboundMessage $ingest) {
    $validated = $request->validate([
        'to' => ['nullable', 'string'],
        'from' => ['required', 'string'],
        'body' => ['required', 'string'],
    ]);

    $adapter = $channels->for(Channel::Sms);

    $address = CorporationAddress::where('address_type', AddressType::Phone)
        ->when(
            isset($validated['to']),
            fn ($query) => $query->where('value', $adapter->normalizeAddress($validated['to'])),
        )
        ->firstOrFail();

    $ingest->handle($address->corporation, $adapter, $adapter->receive([
        'from' => $validated['from'],
        'to' => $address->value,
        'body' => $validated['body'],
        'provider_id' => 'SMtest'.bin2hex(random_bytes(8)),
    ]));

    return response()->noContent();
});

/**
 * Pretend a customer emailed in.
 *
 * The real inbound pipeline — the email adapter normalizing a provider-shaped
 * payload, then the same ingest and threading the webhook will use — with
 * only the provider's signature check missing, because there is no provider
 * yet. Everything downstream is genuinely exercised, including which
 * exchange the message lands in.
 */
Route::post('_test/inbound-email', function (Request $request, ChannelRegistry $channels, IngestInboundMessage $ingest, IngestAddresses $ingestAddresses, ForwardingCheck $forwardingCheck) {
    $validated = $request->validate([
        'to' => ['nullable', 'string'],
        'from' => ['required', 'string'],
        'subject' => ['nullable', 'string'],
        'text' => ['nullable', 'string'],
        'html' => ['nullable', 'string'],
        'message_id' => ['nullable', 'string'],
        'in_reply_to' => ['nullable', 'string'],
        'references' => ['nullable', 'string'],
        // Where the provider actually delivered it — after a forward, the
        // ingest alias rather than `to` (docs/email-plan.md decision 3).
        'recipient' => ['nullable', 'string'],
        // Read by the forwarding check and the auto-reply test, as the
        // webhook passes them.
        'headers' => ['nullable', 'array'],
        'spam' => ['nullable', 'boolean'],
    ]);

    $adapter = $channels->for(Channel::Email);

    $deliveredTo = $validated['recipient'] ?? $validated['to'] ?? null;

    $address = $deliveredTo === null
        ? CorporationAddress::where('address_type', AddressType::Email)->first()
        : $ingestAddresses->resolve($deliveredTo);

    // A forwarding test is judged here and never becomes a conversation —
    // the same step the real webhook takes before ingest.
    if ($forwardingCheck->intercept($validated, $address)) {
        return response()->noContent();
    }

    abort_if($address === null, 404);

    $ingest->handle($address->corporation, $adapter, $adapter->receive([
        'from' => $validated['from'],
        'to' => $address->value,
        'subject' => $validated['subject'] ?? null,
        'text' => $validated['text'] ?? null,
        'html' => $validated['html'] ?? null,
        'message_id' => $validated['message_id'] ?? bin2hex(random_bytes(8)).'@test.invalid',
        'in_reply_to' => $validated['in_reply_to'] ?? null,
        'references' => $validated['references'] ?? null,
        'headers' => $validated['headers'] ?? [],
    ]));

    return response()->noContent();
});

/**
 * Switch the firm on or off for a module, as ops would.
 *
 * The browser suite shares one database and runs single-file, so a test that
 * switches something off is expected to switch it back on again afterwards.
 */
Route::post('_test/module', function (Request $request) {
    $validated = $request->validate([
        'module' => ['required', 'string'],
        'enabled' => ['required', 'boolean'],
    ]);

    $corporation = Corporation::firstOrFail();
    $module = Module::from($validated['module']);

    if ($validated['enabled']) {
        $corporation->modules()->firstOrCreate(['module' => $module]);
    } else {
        $corporation->modules()->where('module', $module)->delete();
    }

    return response()->noContent();
});

/**
 * Mint a photo upload link for the newest conversation.
 *
 * The real endpoint needs a logged-in session, which a Playwright API
 * request context does not carry; everything the link itself does — the
 * token, the hash, the expiry — is the production path.
 */
Route::post('_test/upload-link', function () {
    $conversation = Conversation::latest('id')->firstOrFail();
    $token = UploadLink::newToken();

    $conversation->corporation->uploadLinks()->create([
        'conversation_id' => $conversation->id,
        'token_hash' => UploadLink::hash($token),
        'token' => $token,
        'expires_at' => now()->addDays((int) config('inbox.uploads.link_ttl_days')),
    ]);

    return response()->json(['token' => $token]);
});

/**
 * Send an invitation with one recipient and return their booking link — the
 * real draft, send and (optionally) booking paths, run as the firm's first
 * user, since the Playwright API context carries no session.
 *
 * One visit day, 10:00–12:00 local, one-hour visits: two times. Each link
 * gets a day of its own — ten days out plus one per invitation already
 * there — because the suite shares one inspector and one database, and a
 * time one test booked would otherwise be gone for the next.
 * `same_day_as_last` puts it on the previous link's day instead, for a test
 * where two recipients compete for one time.
 * `book_first` books the first time; `then_notice_hours` then raises the
 * notice, which is how a booking ends up "within the notice";
 * `deadline_passed` and `closed` make the page read-only.
 */
Route::post('_test/booking-link', function (Request $request) {
    $validated = $request->validate([
        'book_first' => ['boolean'],
        'then_notice_hours' => ['nullable', 'integer'],
        'deadline_passed' => ['boolean'],
        'closed' => ['boolean'],
        'same_day_as_last' => ['boolean'],
    ]);

    $corporation = Corporation::firstOrFail();
    $user = $corporation->users()->firstOrFail();
    $staff = $corporation->staff()->firstOrFail();
    $day = CarbonImmutable::now($corporation->timezone)
        ->addDays(10 + $corporation->invitations()->count() - (($validated['same_day_as_last'] ?? false) ? 1 : 0))
        ->format('Y-m-d');

    $invitation = app(SaveDraft::class)->handle($corporation, null, [
        'title' => 'E2E booking',
        'action' => 'booking',
        'subject' => 'Inspection of {adresse}',
        'body_html' => '<p>Dear {navn}</p><p>{link}</p>',
        'deadline' => null,
        'schedule' => [
            'visit_minutes' => 60,
            'gap_minutes' => 0,
            'rounding_minutes' => 60,
            'notice_hours' => 0,
            'staff_ids' => [$staff->id],
            'days' => [['date' => $day, 'starts_at' => '10:00', 'ends_at' => '12:00', 'staff_id' => null]],
            'breaks' => [],
        ],
        'recipients' => [[
            'customer_id' => null,
            'email' => 'booking-'.Str::lower(Str::random(8)).'@example.com',
            'name' => 'Bo Booker',
            'address' => 'Vestergade 4, 2. tv',
        ]],
    ], $user);

    app(SendInvitation::class)->handle($invitation, $user);
    $recipient = $invitation->recipients()->firstOrFail();

    if ($validated['book_first'] ?? false) {
        app(RecipientBooking::class)->book($recipient, CarbonImmutable::parse("{$day} 10:00", $corporation->timezone));
    }
    if (isset($validated['then_notice_hours'])) {
        $invitation->bookingSchedule->update(['notice_hours' => $validated['then_notice_hours']]);
    }
    if ($validated['deadline_passed'] ?? false) {
        $invitation->update(['deadline_at' => now()->subMinute()]);
    }
    if ($validated['closed'] ?? false) {
        $invitation->update(['status' => InvitationStatus::Closed, 'closed_at' => now()]);
    }

    $recipient->refresh();

    return response()->json(['token' => $recipient->token, 'invitation_id' => $invitation->id, 'customer_id' => $recipient->customer_id]);
});
