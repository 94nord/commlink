<?php

use App\Enums\Module;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\MobileTokenController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\BookingPageController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\CaseFileController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ConversationNoteController;
use App\Http\Controllers\ConversationThreadController;
use App\Http\Controllers\CorporationController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerEmailController;
use App\Http\Controllers\CustomerInvitationController;
use App\Http\Controllers\CustomerPhoneController;
use App\Http\Controllers\IdentityController;
use App\Http\Controllers\InboxViewController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MailgunEventController;
use App\Http\Controllers\MailgunInboundController;
use App\Http\Controllers\PhotoUploadController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\UploadLinkController;
use App\Http\Middleware\VerifyMailgunSignature;
use App\Models\CorporationModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// There is no inbound SMS webhook right now: Twilio is gone and the Sinch
// one arrives in slice 3 of docs/sinch-plan.md. Until then a text can only
// be simulated, through `_test/inbound-sms` or `_dev/inbound-sms`, both of
// which run the real adapter and the real ingest.

// Inbound email from Mailgun's one catch-all route. Authenticated by
// Mailgun's signature; the path segment only keeps the URL unguessable.
// Throttled generously: Mailgun delivers in bursts, a stranger should not.
Route::post('webhooks/mailgun/{token}', MailgunInboundController::class)
    ->middleware(['throttle:600,1', VerifyMailgunSignature::class])
    ->name('webhooks.mailgun.inbound');

// Mailgun's delivery events — the permanent failures and rejections that
// become a line in the conversation and a Failed invitation recipient.
// Webhooks are set per sending domain in Mailgun, so each firm's domain
// points here. Same signature, same unguessable path.
Route::post('webhooks/mailgun/{token}/events', MailgunEventController::class)
    ->middleware(['throttle:600,1', VerifyMailgunSignature::class])
    ->name('webhooks.mailgun.events');

// The customer's photo upload page. No account, no session behind it — the
// token in the URL is the whole authority, which is why it is narrow (one
// conversation), bounded (a fixed number of pictures) and short-lived, and
// why these two routes are rate limited. Unknown, expired and used-up tokens
// are all resolved to the same 404 by the binding in AppServiceProvider.
Route::middleware('throttle:20,1')->group(function () {
    Route::get('uploads/{uploadLink}', [PhotoUploadController::class, 'show'])->name('uploads.show');
    Route::post('uploads/{uploadLink}', [PhotoUploadController::class, 'store'])->name('uploads.store');
});

// A recipient's booking page (docs/invitations-plan.md, slice 5): the same
// kind of door as an upload link — the token is the authority, so the routes
// are rate limited, and an unknown, expired or switched-off link is one 404
// (the binding in AppServiceProvider).
Route::middleware('throttle:30,1')->group(function () {
    Route::get('b/{bookingLink}', [BookingPageController::class, 'show'])->name('booking-page.show');
    Route::post('b/{bookingLink}/booking', [BookingPageController::class, 'book'])->name('booking-page.book');
    Route::delete('b/{bookingLink}/booking', [BookingPageController::class, 'cancel'])->name('booking-page.cancel');
    Route::get('b/{bookingLink}/logo', [BookingPageController::class, 'logo'])->name('booking-page.logo');
});

Route::post('login', [AuthenticatedSessionController::class, 'store'])->name('login');
Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
Route::post('reset-password', [NewPasswordController::class, 'store'])->name('password.store');

// The mobile app's login. Same credentials as the web login above, but it
// answers with a bearer token instead of a session cookie — a native client
// sends no Origin header, so Sanctum never treats it as first-party and it
// falls through to the token guard.
Route::post('mobile/token', [MobileTokenController::class, 'store'])->name('mobile.token');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    // Its own route because the web logout invalidates a session, which a
    // token-authenticated request does not have.
    Route::post('mobile/logout', [MobileTokenController::class, 'destroy'])->name('mobile.logout');
    // The modules ride along here rather than as an appended User attribute,
    // which would cost a query everywhere a user is serialized (message and
    // note authors included). web/ reads them to show what the firm has.
    Route::get('user', function (Request $request) {
        $user = $request->user()->loadMissing('staff');

        return [
            ...$user->toArray(),
            'modules' => CorporationModule::where('corporation_id', $user->corporation_id)
                ->pluck('module')
                ->map(fn (Module $module) => $module->value)
                ->values(),
            // The composer puts it under every email reply, for everyone.
            'email_footer_html' => $user->corporation->email_footer_html,
        ];
    });

    // Invitationer (docs/invitations-plan.md), only for a firm switched on
    // for the module.
    Route::middleware('module:invitations')->group(function () {
        Route::get('customers/{customer}/invitations', [CustomerInvitationController::class, 'index'])
            ->whereNumber('customer')
            ->name('customers.invitations.index');
        Route::get('invitations', [InvitationController::class, 'index'])->name('invitations.index');
        Route::get('invitations/options', [InvitationController::class, 'options'])->name('invitations.options');
        Route::post('invitations', [InvitationController::class, 'store'])->name('invitations.store');
        // Computes from the form as sent, saved or not; a saved draft passes
        // its id in the body for its timezone.
        Route::post('invitations/preview', [InvitationController::class, 'preview'])->name('invitations.preview');
        Route::get('invitations/{invitation}', [InvitationController::class, 'show'])
            ->whereNumber('invitation')
            ->name('invitations.show');
        Route::put('invitations/{invitation}', [InvitationController::class, 'update'])
            ->whereNumber('invitation')
            ->name('invitations.update');
        Route::post('invitations/{invitation}/send', [InvitationController::class, 'send'])
            ->whereNumber('invitation')
            ->name('invitations.send');
        Route::post('invitations/{invitation}/close', [InvitationController::class, 'close'])
            ->whereNumber('invitation')
            ->name('invitations.close');
        Route::post('invitations/{invitation}/reopen', [InvitationController::class, 'reopen'])
            ->whereNumber('invitation')
            ->name('invitations.reopen');
        Route::post('invitations/{invitation}/recipients', [InvitationController::class, 'addRecipients'])
            ->whereNumber('invitation')
            ->name('invitations.recipients.store');
        Route::delete('invitations/{invitation}/recipients/{recipient}', [InvitationController::class, 'removeRecipient'])
            ->whereNumber(['invitation', 'recipient'])
            ->name('invitations.recipients.destroy');
        Route::put('invitations/{invitation}/schedule', [InvitationController::class, 'updateSchedule'])
            ->whereNumber('invitation')
            ->name('invitations.schedule.update');
        Route::post('invitations/{invitation}/schedule/preview', [InvitationController::class, 'previewSchedule'])
            ->whereNumber('invitation')
            ->name('invitations.schedule.preview');
        Route::get('invitations/{invitation}/calendar', [InvitationController::class, 'calendar'])
            ->whereNumber('invitation')
            ->name('invitations.calendar');
        Route::post('invitations/{invitation}/bookings', [InvitationController::class, 'book'])
            ->whereNumber('invitation')
            ->name('invitations.bookings.store');
        Route::put('invitations/{invitation}/bookings/{booking}', [InvitationController::class, 'moveBooking'])
            ->whereNumber(['invitation', 'booking'])
            ->name('invitations.bookings.update');
        Route::post('invitations/{invitation}/bookings/{booking}/cancel', [InvitationController::class, 'cancelBooking'])
            ->whereNumber(['invitation', 'booking'])
            ->name('invitations.bookings.cancel');
        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->whereNumber('invitation')
            ->name('invitations.destroy');
    });

    Route::apiResource('customers', CustomerController::class)->except(['create', 'edit']);
    Route::post('customers/{customer}/phones', [CustomerPhoneController::class, 'store'])
        ->whereNumber('customer')
        ->name('customers.phones.store');
    Route::delete('customers/{customer}/phones/{phone}', [CustomerPhoneController::class, 'destroy'])
        ->whereNumber(['customer', 'phone'])
        ->name('customers.phones.destroy');
    Route::post('customers/{customer}/emails', [CustomerEmailController::class, 'store'])
        ->whereNumber('customer')
        ->name('customers.emails.store');
    Route::delete('customers/{customer}/emails/{email}', [CustomerEmailController::class, 'destroy'])
        ->whereNumber(['customer', 'email'])
        ->name('customers.emails.destroy');

    // Sager (docs/cases-plan.md). Core, not a module: every firm has them.
    Route::apiResource('cases', CaseFileController::class)
        ->parameters(['cases' => 'caseFile'])
        ->except(['create', 'edit'])
        ->whereNumber('caseFile');
    // Udsendelser (docs/cases-plan.md, slice 5).
    Route::get('broadcasts', [BroadcastController::class, 'index'])->name('broadcasts.index');
    Route::post('broadcasts', [BroadcastController::class, 'store'])->name('broadcasts.store');
    Route::post('broadcasts/preview', [BroadcastController::class, 'preview'])->name('broadcasts.preview');
    Route::get('broadcasts/{broadcast}', [BroadcastController::class, 'show'])->whereNumber('broadcast')->name('broadcasts.show');
    Route::patch('broadcasts/{broadcast}', [BroadcastController::class, 'update'])->whereNumber('broadcast')->name('broadcasts.update');
    Route::delete('broadcasts/{broadcast}', [BroadcastController::class, 'destroy'])->whereNumber('broadcast')->name('broadcasts.destroy');
    Route::post('broadcasts/{broadcast}/send', [BroadcastController::class, 'send'])->whereNumber('broadcast')->name('broadcasts.send');
    Route::post('broadcasts/{broadcast}/recipients', [BroadcastController::class, 'addRecipients'])->whereNumber('broadcast')->name('broadcasts.recipients.store');
    Route::delete('broadcasts/{broadcast}/recipients/{recipient}', [BroadcastController::class, 'removeRecipient'])
        ->whereNumber(['broadcast', 'recipient'])
        ->name('broadcasts.recipients.destroy');
    Route::get('cases/{caseFile}/messages', [CaseFileController::class, 'messages'])
        ->whereNumber('caseFile')
        ->name('cases.messages');
    Route::post('cases/{caseFile}/close', [CaseFileController::class, 'close'])
        ->whereNumber('caseFile')
        ->name('cases.close');
    Route::post('cases/{caseFile}/reopen', [CaseFileController::class, 'reopen'])
        ->whereNumber('caseFile')
        ->name('cases.reopen');

    // Tags and the projekter that group them (docs/cases-plan.md, slice 2).
    // Everyone is admin today (D2), so no gate on managing them.
    Route::get('tags', [TagController::class, 'index'])->name('tags.index');
    Route::post('tags', [TagController::class, 'store'])->name('tags.store');
    Route::patch('tags/{tag}', [TagController::class, 'update'])->whereNumber('tag')->name('tags.update');
    Route::delete('tags/{tag}', [TagController::class, 'destroy'])->whereNumber('tag')->name('tags.destroy');
    Route::post('tags/{tag}/merge', [TagController::class, 'merge'])->whereNumber('tag')->name('tags.merge');
    Route::post('tags/{tag}/attach', [TagController::class, 'attach'])->whereNumber('tag')->name('tags.attach');
    Route::post('tags/{tag}/detach', [TagController::class, 'detach'])->whereNumber('tag')->name('tags.detach');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->whereNumber('project')->name('projects.update');
    Route::post('projects/{project}/archive', [ProjectController::class, 'archive'])->whereNumber('project')->name('projects.archive');
    Route::post('projects/{project}/reopen', [ProjectController::class, 'reopen'])->whereNumber('project')->name('projects.reopen');
    Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->whereNumber('project')->name('projects.destroy');

    // The shared inbox. Visible to everyone in the firm, so no admin gate.
    Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
    // Visninger (docs/cases-plan.md, slice 6).
    Route::get('inbox-views', [InboxViewController::class, 'index'])->name('inbox-views.index');
    Route::post('inbox-views', [InboxViewController::class, 'store'])->name('inbox-views.store');
    Route::post('inbox-views/reorder', [InboxViewController::class, 'reorder'])->name('inbox-views.reorder');
    Route::patch('inbox-views/{view}', [InboxViewController::class, 'update'])->whereNumber('view')->name('inbox-views.update');
    Route::delete('inbox-views/{view}', [InboxViewController::class, 'destroy'])->whereNumber('view')->name('inbox-views.destroy');
    Route::get('conversations/counts', [ConversationController::class, 'counts'])->name('conversations.counts');
    Route::post('conversations', [ConversationController::class, 'store'])->name('conversations.store');
    // Before the {conversation} routes, and they only match numbers, so
    // "resolve" is never mistaken for an id.
    Route::get('conversations/resolve', [ConversationController::class, 'resolve'])->name('conversations.resolve');
    Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->whereNumber('conversation')->name('conversations.show');
    Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->whereNumber('conversation')->name('conversations.update');
    Route::post('conversations/{conversation}/messages', [ConversationMessageController::class, 'store'])
        ->whereNumber('conversation')
        ->name('conversations.messages.store');
    // The whole email behind a message in the timeline: headers, quoted
    // chain and footer — what "Vis hele mailen" opens.
    Route::patch('conversations/{conversation}/messages/{message}', [ConversationMessageController::class, 'update'])
        ->whereNumber(['conversation', 'message'])
        ->name('conversations.messages.update');
    Route::patch('conversations/{conversation}/threads/{thread}', [ConversationThreadController::class, 'update'])
        ->whereNumber(['conversation', 'thread'])->name('conversations.threads.update');
    Route::get('conversations/{conversation}/messages/{message}/original', [ConversationMessageController::class, 'original'])
        ->whereNumber(['conversation', 'message'])
        ->name('conversations.messages.original');
    Route::post('conversations/{conversation}/link', [ConversationController::class, 'link'])->whereNumber('conversation')->name('conversations.link');
    // Staff-only annotations — never sent to the customer, so no channel
    // adapter, no thread. See ConversationNoteController.
    Route::post('conversations/{conversation}/notes', [ConversationNoteController::class, 'store'])
        ->whereNumber('conversation')
        ->name('conversations.notes.store');
    Route::patch('conversations/{conversation}/notes/{note}', [ConversationNoteController::class, 'update'])
        ->whereNumber(['conversation', 'note'])
        ->name('conversations.notes.update');
    Route::delete('conversations/{conversation}/notes/{note}', [ConversationNoteController::class, 'destroy'])
        ->whereNumber(['conversation', 'note'])
        ->name('conversations.notes.destroy');
    Route::get('conversations/{conversation}/upload-link', [UploadLinkController::class, 'show'])
        ->whereNumber('conversation')
        ->name('conversations.upload-link.show');
    Route::post('conversations/{conversation}/upload-link', [UploadLinkController::class, 'store'])
        ->whereNumber('conversation')
        ->name('conversations.upload-link.store');
    // Addressed on its own, not through the message it arrived with: a case
    // will point at the same file, and it has no reason to know that id.
    Route::get('attachments/{attachment}', AttachmentController::class)
        ->whereNumber('attachment')
        ->name('attachments.show');
    Route::post('identities/{identity}/unlink', [IdentityController::class, 'unlink'])->whereNumber('identity')->name('identities.unlink');

    Route::middleware('admin')->group(function () {
        Route::apiResource('staff', StaffController::class)->except(['create', 'edit']);
        Route::post('staff/{staff}/invite', [StaffController::class, 'invite'])->name('staff.invite');

        Route::get('corporation', [CorporationController::class, 'edit'])->name('corporation.edit');
        Route::put('corporation/email-footer', [CorporationController::class, 'updateEmailFooter'])->name('corporation.email-footer.update');
        Route::get('corporation/logo', [CorporationController::class, 'logo'])->name('corporation.logo');
        Route::post('corporation/logo', [CorporationController::class, 'uploadLogo'])->name('corporation.logo.store');
        Route::delete('corporation/logo', [CorporationController::class, 'deleteLogo'])->name('corporation.logo.destroy');
    });

    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');
});
