# Attachments — Implementation Plan

Files on messages, in both directions: what a customer emails in, and what
the firm attaches to a reply. Same rules as `docs/inbox-plan.md` and
`docs/email-plan.md` — each slice independently shippable, verification at
the end, one slice worked to completion before the next. The inbox core rule
is audited every slice: **nothing in the core may know about a specific
channel.**

Email is what forces this, but almost none of it is email-specific. The
`message_attachments` table, the storage path, the serving endpoint and the
timeline rendering were all built channel-agnostic during slices 4 and 7 of
`docs/inbox-plan.md` and are reused as they stand. What is missing is a
channel-neutral way to *get bytes in*, any way at all to *send bytes out*,
and a serving policy that is safe once the files come from strangers.

Open questions that need an answer before their slice starts are collected
at the bottom — none block slice 1.

## What already exists

- `message_attachments` + `App\Models\MessageAttachment`: `corporation_id`,
  `message_id`, `content_type`, `filename`, `path`, `byte_size`. No channel
  column, deliberately.
- `AttachmentController` — streams one file by its own id, corporation-
  scoped, forced download for anything that is not `image/*`.
- `web/src/pages/inbox/attachment.tsx` — image thumbnail + lightbox, file
  card for everything else, already rendered in every bubble.
- `StoreUploadedPhotos` — the upload-link path, which writes exactly these
  rows and proves the storage half works.
- `ChannelCapabilities::supportsAttachments` — declared `true` on email and
  `false` on SMS, and **read by nothing**.

## What is actually missing

1. **The core fetches attachments with Twilio's credentials.**
   `IngestInboundMessage::storeAttachments()` does
   `Http::withBasicAuth(config('services.twilio.sid'), …)` on a URL from the
   payload. That is a channel-specific fact hardcoded in the one class whose
   job is to be channel-blind, and it does not describe email at all: a mail
   provider hands parts over as multipart form data in the webhook itself,
   with no URL and no auth.
2. **There is no outbound path.** `OutboundEmail` has no attachments field,
   `MailEmailTransport` never attaches anything, `SendOutboundMessage` takes
   only a body, and a `MessageAttachment` row cannot exist before the message
   it hangs off — so a file picked in the composer has nowhere to live
   between being chosen and being sent.
3. **Serving is only safe by accident.** `AttachmentController` renders any
   `image/*` inline, on the API origin, which is the origin holding the
   session cookie. Nothing can reach that today — the upload link allowlists
   `jpg,jpeg,png,webp,pdf` and Danish MMS never arrives — but inbound email
   accepts whatever a stranger sends, and `image/svg+xml` is a scriptable
   document that would be served inline, same-origin, to a logged-in user.
4. **PHP's own upload ceiling is far below what the app already
   promises.** nginx allows 64 MB
   (`docker/nginx/templates/default.conf.template`), but `server/Dockerfile`
   installs `php.ini-production` unmodified and overrides nothing, so
   PHP-FPM runs on `upload_max_filesize=2M` / `post_max_size=8M`. A 10 MB
   attachment fails before any application code runs.

   This is not only a future problem: `uploads.max_total_kilobytes`
   defaults to **25600 KB**, so the photo upload link already advertises a
   ceiling three times higher than PHP will accept. A customer submitting
   more than 8 MB of photos today gets a failure that no validation message
   in the app explains — the request never reaches Laravel. Slice 2 fixes
   this for both paths at once.

## Binding decisions

1. **The adapter that describes an attachment is the one that realizes it.**
   `CanonicalInbound::$attachments` stops being
   `list<array{url, contentType}>` and becomes
   `list<App\Inbox\InboundAttachment>` — a value object carrying
   `filename`, `contentType` and a closure that returns the bytes. SMS builds
   one whose closure does the Twilio-authed GET; email builds one that simply
   hands over the multipart part it already holds. The core calls
   `->bytes()` and stores the result, knowing nothing about either.

   Rejected: an optional `FetchesAttachments` interface mirroring
   `ResolvesThreads`. It would work, but it splits one fact — *this
   attachment, and how to get it* — across two places, and the core would
   still be the thing deciding when a URL needs fetching and when it does
   not.

   ⚠️ A closure is not serializable. This is safe today because ingest is
   synchronous end to end, and it must be stated where the class lives: if
   ingest is ever queued, the closure has to become a small serializable
   descriptor the adapter can re-hydrate.

2. **Outbound files are staged before the message exists.** A file picked in
   the composer is uploaded immediately to `POST /api/attachments`, which
   returns an id; sending passes the ids. Rejected: one multipart POST
   carrying body and files together — it re-uploads 20 MB every time
   validation rejects the body, gives no per-file progress, offers no way to
   remove one file of five, and loses everything if the send fails.

3. **A staged file is a `message_attachments` row with a null
   `message_id`.** Promotion on send is then one `UPDATE`, with no second
   table and no copy of the bytes. This does put a draft-shaped row in the
   core table, which is the cost; the alternative — a `staged_attachments`
   table promoted by copy — moves files on the happy path, which is worse.

   For this to work the storage path must not name the message:
   `attachments/{corporation_id}/{ulid}` replaces
   `attachments/{corporation_id}/{message_id}/{index}`. Path is stored per
   row, so nothing existing has to move — old rows keep their old paths.

4. **`supportsAttachments` becomes load-bearing.** The paperclip is rendered
   only when the adapter for the target thread's channel says the channel
   carries files, and `SendOutboundMessage` refuses attachments on a channel
   that does not — the same shape as the existing `supportsRichText` drop,
   and enforced server-side so a stale browser tab cannot post an MMS into a
   channel that has none.

5. **Limits are a total per message, not a per-file rule** — the same
   reasoning as `uploads.max_total_kilobytes`, and for the same reason: it is
   how a person actually thinks about "how much can I send at once."

   Outbound default **18 MB raw**. Providers advertise ~25 MB, but MIME
   base64-encodes attachments and inflates them by roughly a third, so 25 MB
   of files is a ~34 MB message that bounces. 18 MB raw ≈ 24 MB on the wire.
   Naming the honest number in config beats discovering it through a bounce
   the firm never sees.

   Inbound has no ceiling we can impose on the sender, only one on what we
   are willing to persist. Over the cap, the message still files and the
   skipped part is recorded in `channel_data` — never a silently dropped
   file, and never a lost message.

6. **No type allowlist outbound.** A trades firm sends PDFs, photos,
   spreadsheets, the odd CAD export. We are the sender, the recipient's own
   mail provider does the filtering, and guessing at a list here would block
   legitimate work to prevent nothing.

   Inbound cannot have one either — a customer sends what they send — so
   **the type policy lives at the serving end, not the storing end** (see 7).

7. **Inline rendering is an allowlist, not a negation.** `AttachmentController`
   stops asking "is this not an image?" and starts asking "is this one of
   `image/jpeg`, `image/png`, `image/gif`, `image/webp`?" Everything else,
   SVG included, is a forced download. Alongside it:
   `X-Content-Type-Options: nosniff`, a `Content-Security-Policy` of
   `default-src 'none'; sandbox` on the response, and a filename stripped to
   something safe for a `Content-Disposition` header.

   And the stored `content_type` for an inbound file is a stranger's claim
   about their own file, so it is **sniffed on ingest** (Fileinfo, the same
   mechanism `mimes:` already relies on) and the sniffed value is what gets
   stored and served, falling back to `application/octet-stream`.

8. **Inline (`cid:`) parts are stored, not shown, in v1.** A reply from
   Outlook carries its signature logo as a real MIME part; showing it would
   put a 2 KB image tile under every message in the chain. So parts get
   `content_id` and `is_inline`, the strip shows only the parts a person
   meant as files, and the rest sit on disk waiting for slice 7 to render
   them in the body properly. Hiding them is reversible; not storing them
   would not be.

9. **Erasing a customer deletes their attachment files.** Message bodies
   and `channel_data` deliberately survive an erasure — that is the firm's
   record of what was actually said — but a photograph of someone's home,
   their damaged bathroom, or a document they handed over is a different
   category of data, and keeping it indefinitely after an erasure request is
   not defensible.

   So the bytes go, and the row stays as a tombstone: `filename`,
   `content_type` and `byte_size` are kept, plus a new `purged_at`, so the
   timeline can say *a file was here and it has been removed* instead of
   showing a tile whose download 404s. Keeping the filename is the same
   judgement that keeps message bodies — it is part of what happened — and
   is the one part of this that is cheap to reverse if it turns out the
   filenames themselves need scrubbing too.

   This is channel-blind and applies to every attachment the firm holds,
   including the MMS and upload-link files that predate email.

10. **A sent message appears immediately, on every channel, with a sending
    indicator.** Delivery moves to the queue and the timeline shows the
    message the moment it is written — sending, then sent, or failed with a
    retry. SMS and email alike: two delivery models would mean two failure
    experiences and two sets of states to build and test, to save about a
    second on a text.

    This is not optimistic UI. The row is real and has a real id before the
    browser draws it, so there is nothing to reconcile and nothing to roll
    back if delivery fails — only a state to update, which the existing
    Reverb push already knows how to deliver. Slice 5.

11. **A failed message can be discarded. Nothing can be deleted.** The
    messages table declares itself append-only — *"this is the record of
    what was actually said to a customer"* — and that rule stands for
    anything that went out. But a message that failed to send was never said
    to the customer: it is a draft that did not make it, and leaving it in
    the thread forever makes the conversation misleading at a glance. So a
    `failed` message can be discarded, a `sent` one never can, and there is
    no delete anywhere.

    Discard is a **state, not a row deletion**, for the same reason the
    retry policy is careful: if we recorded a failure for a message the
    provider actually delivered, a hard delete destroys the only evidence we
    ever sent it. The row survives, hidden from the timeline, with
    `message.discarded` on the spine. Attachments on a discarded message are
    purged — they never went anywhere.

12. **`app/` is untouched.** Shell only, per the scope rules — no attachment
    UI on mobile until asked.

## Data model changes

```
message_attachments   message_id → NULLABLE (a staged file exists before the
                        message it will be sent on; null + old = sweepable)
                      + uploaded_by_user_id nullable FK → users, nullOnDelete
                        (who staged it; null for everything inbound)
                      + content_id nullable string (email's Content-ID,
                        without brackets — what a body's cid: refers to)
                      + is_inline boolean default false
                      index (corporation_id, message_id)

                      ⚠️ Making message_id nullable rebuilds the table on
                      SQLite. message_attachments carries no partial unique
                      index today, so there is no WHERE clause to lose — but
                      the migration must confirm that rather than assume it
                      (CLAUDE.md, and 2026_08_23_000008 for the pattern).

New path scheme       attachments/{corporation_id}/{ulid} for new rows only.
                      Existing rows keep their stored paths; no file moves.

                      + purged_at nullable timestamp (erasure took the
                        bytes; the row survives as a tombstone)

messages              + delivery_state string default 'sent'
                        (queued|sent|failed|discarded) — 'sent' as the
                        default is what keeps every existing row correct
                        without a backfill
                      + delivery_error nullable text (what the transport
                        said, for the retry affordance)

                      No discarded_at column: the spine already records
                      message.discarded with its own timestamp, and a second
                      copy would be one more thing that can disagree.
                      'stalled' is likewise not a state — it is queued for
                      longer than it should be, computed at read time, and
                      storing it would need something to write it.

                      messages is not on CLAUDE.md's partial-index trap list
                      (conversations, identities, threads, customers), but
                      the migration should confirm that rather than trust it.

config/inbox.php      attachments.max_total_kilobytes  (outbound, 18432)
                      attachments.max_inbound_kilobytes (what we persist per
                        inbound message, 51200)
                      attachments.stage_ttl_hours (6)
                      queue_sends (bool, true) — top level, not under
                        attachments: this governs every send now, not just
                        the ones carrying files
                      stalled_after_seconds (120) — past this, a message
                        still queued is shown as stalled rather than sending
```

## Slices

### Slice 1 — Channel-neutral ingestion + serving hardening

Provider-independent, and first because it is the security half. Nothing
new is sendable at the end of it; SMS behaves exactly as before.

- [ ] `App\Inbox\InboundAttachment`: `filename`, `contentType`, `bytes()`,
      built from a closure. The docblock carries the queueing caveat from
      binding decision 1.
- [ ] `CanonicalInbound::$attachments` retyped to
      `list<InboundAttachment>`.
- [ ] `SmsChannelAdapter::receive()` builds them with the Twilio-authed
      fetch closure — the `services.twilio.*` reference moves here, out of
      `IngestInboundMessage`, which is where it always belonged.
- [ ] `IngestInboundMessage::storeAttachments()` becomes channel-blind:
      call `bytes()`, sniff the type, write to
      `attachments/{corp}/{ulid}`, create the row. Keeps its existing
      best-effort posture (one file that will not come down must not cost
      the message it came with) and its position after the commit.
- [ ] Inbound total cap: stop at `max_inbound_kilobytes`, record what was
      skipped into the message's `channel_data`.
- [ ] `AttachmentController`: inline allowlist, `nosniff`, CSP sandbox,
      sanitized `Content-Disposition` filename.
- [ ] Tests: MMS ingest unchanged (the existing suite must pass untouched);
      an `image/svg+xml` attachment serves as a download, not inline; a
      file claiming `image/png` that is really a PDF stores as a PDF; the
      inbound cap skips rather than fails; a filename containing quotes and
      newlines cannot break the header.
- [ ] Verify: `make unit`, `make test`.

### Slice 2 — Outbound attachments: staging and send

Provider-independent — dev sends land in Mailpit, where the MIME can be
read on the wire.

- [ ] Migration per the data model above.
- [ ] `App\Inbox\Actions\StageAttachment` + `StoreStagedAttachmentRequest`:
      one file per request, corporation-scoped, `uploaded_by_user_id` set
      from the authed user. Size checked against the per-message cap as a
      first cut (a single file over the total can never be sendable).
- [ ] `POST /api/attachments` and `DELETE /api/attachments/{attachment}`
      (authed, tenant-scoped; delete refuses a row that already has a
      `message_id` — a sent message's files are history, not a draft).
- [ ] `SendOutboundMessage` takes `?array $attachmentIds`. In order: refuse
      if the channel's `supportsAttachments` is false; resolve the ids
      through the corporation and refuse any that are already promoted or
      belong to someone else; sum `byte_size` and refuse over
      `max_total_kilobytes`; then, inside the existing transaction, set
      `message_id` on each before `$adapter->send()` runs, so the adapter
      sees a message with its files attached.
- [ ] The empty-body rule bends: a message with attachments and no words is
      a legitimate send. `inbox.nothing_to_send` fires only when there is
      neither text nor a file.
- [ ] `OutboundEmail::$attachments`; `MailEmailTransport` calls
      `->addPart(new DataPart(...))` with filename and content type;
      `LogEmailTransport` logs names and sizes so the log transport stays
      informative.
- [ ] `StoreConversationMessageRequest` + `ConversationMessageController`
      accept and pass `attachmentIds`; the response payload carries the
      promoted attachments so the timeline renders them without a refetch.
- [ ] `config/inbox.php` `attachments` block + `.env.example` entries.
- [ ] `php.ini` overrides in `server/Dockerfile` (`upload_max_filesize`,
      `post_max_size`, and `memory_limit` above them) sized over the
      outbound cap, applied to every stage — dev, test and prod — since a
      limit that only bites in one environment is a bug that only appears
      in one environment. This is also what makes the existing 25 MB photo
      upload link honest, so `PhotoUploadTest` should gain a case at a size
      that currently dies in PHP.
- [ ] `app:prune-staged-attachments` + a scheduler entry: delete rows with
      a null `message_id` older than `stage_ttl_hours`, files and all.
- [ ] Tests: send with two files → both promoted, both on the wire in
      Mailpit with the right names and types; over-cap refused with the
      total named; SMS thread + attachment ids → refused; an id from another
      firm → 404; an already-sent id → refused; a failed send leaves the
      staged rows unpromoted and no message behind; the pruner spares a
      promoted row and takes an orphan.
- [ ] Verify: `make unit`, `make test`.

### Slice 3 — Composer UI

- [ ] Paperclip in the composer toolbar, rendered only when the *send
      target's* channel supports attachments — the same rule `canFormat`
      follows, and for the same reason: it is the exchange being replied
      into that decides, never the conversation as a whole.
- [ ] Drag-and-drop onto the composer and paste-from-clipboard, both
      routing to the same staging call. A pasted image becomes an ordinary
      attachment, not an inline one (see slice 7).
- [ ] A chip per pending file: name, size, upload progress, remove. Send is
      disabled while any upload is in flight, and the running total is shown
      once it passes half the cap so the ceiling is visible before it is
      hit rather than after.
- [ ] Files staged but never sent are dropped when the composer is
      abandoned — a `DELETE` on unmount best-effort, with the pruner as the
      real guarantee.
- [ ] `da`/`en` i18n keys.
- [ ] Playwright: attach two files to an email reply → both appear in the
      bubble after send and in Mailpit; the paperclip is absent on an SMS
      conversation; an over-cap selection is refused in the browser and,
      when forced past it, by the server.
- [ ] Verify: `make unit`, `make test`.

### Slice 4 — Inbound email attachments end to end

The provider-independent half is buildable now; only the real webhook's
field names wait on `docs/email-plan.md` open question 1.

- [ ] `EmailChannelAdapter::receive()` maps parts to `InboundAttachment`,
      reading each part's filename, content type, `Content-ID` and
      `Content-Disposition`, and setting `content_id` / `is_inline` from
      them.
- [ ] `_test/inbound-email` and `_dev/inbound-email` accept multipart file
      parts alongside the fields they already take, so both the Playwright
      suite and the dev simulator can send a mail with a photo on it.
- [ ] `devtools/` gains a file picker, on **both** the email and the SMS
      form. Email is the obvious one; the SMS side matters more than it
      looks, because the MMS ingest path is written, tested and
      *unreachable* — Danish carriers drop the media before Twilio sees it,
      so every real inbound arrives with `num_media: 0`. A file picker on
      the dev simulator is the only way a developer can exercise that code
      against a running stack at all.
      Both `_dev/inbound-sms` and `_dev/inbound-email` therefore accept
      multipart file parts, and each builds `InboundAttachment`s the way its
      own adapter would — the SMS one wrapping the uploaded bytes directly
      rather than minting a fake Twilio media URL to immediately re-fetch.
      ⚠️ Ordering: `devtools/` does not exist yet (slice 6 of
      `docs/email-plan.md` is unstarted). If that slice lands first this is
      an extension of it; if this plan gets there first, these two bullets
      are the spec and slice 6 inherits them.
- [ ] `web/`: the attachment strip filters out `is_inline` parts.
- [ ] Tests: mail with one attachment and one signature logo → one tile
      shown, two rows stored; a part with no filename gets a sensible
      fallback; an inbound `.exe` stores and serves as a download.
- [ ] **Blocked on the provider:** the real webhook controller's multipart
      parsing. Deliberately not stubbed — it is a rename of their field
      names into the shape above and nothing more, exactly like the text
      half already waiting in `docs/email-plan.md` slice 4.
- [ ] Verify: `make unit`, `make test`.

### Slice 5 — Queued delivery: the message appears on send, every channel

**What this is for.** Pressing send puts the message in the timeline
immediately, marked as sending, and it settles a moment later into sent or
into failed-with-a-retry. On **both SMS and email**, with no carve-out —
one path through the code, and one behaviour a person has to learn.

**Why it is possible now.** `SendOutboundMessage`'s docblock rejects
queueing outright: *"a text that silently failed in a jobs table nobody
reads is worse than one that fails in front of the person who wrote it."*
That was written before Reverb. There is now a live push to the browser, and
`BroadcastInboxUpdate` already sits on the `DomainEventRecorded` spine
turning `message.sent` into an `InboxUpdated` push. A failed send no longer
has to rot unread — it comes back over the socket in seconds and says so in
the timeline. The premise the old rule rested on is simply gone.

**Already in place:** `QUEUE_CONNECTION=database` with the `jobs` table
migrated, and the whole Reverb push path.
**Missing:** any delivery state on a message, and a worker —
`docker-compose.yml` runs `schedule:work` in `scheduler`/`scheduler-dev`,
but `queue:work` nowhere.

⚠️ **This slice depends on nothing else here and can be pulled to the
front.** It is in an attachments plan because large attachments are what
made a synchronous send untenable, but nothing in it needs attachments to
exist — it is a standalone change to how every message is sent and shown. If
the sending indicator is wanted before the attachment work starts, this is
the slice to do first, and slice 2 then lands on top of a send path that is
already queued rather than converting one.

**Every send queues, including a bare SMS.** An earlier draft of this plan
queued only sends carrying attachments, to preserve the synchronous
behaviour where the old reasoning was written for. That is now rejected: two
delivery models means two failure experiences, two sets of UI states and two
paths to test, in exchange for saving about a second on a text. One model,
always, is both simpler to build and simpler to look at.

**The split is at the wire, not before it.** Everything a person should be
told instantly — the firm is not switched on for the channel, the channel
cannot carry an attachment, the body is over the channel's limit, there is
nothing to send — is judged here, synchronously, and still lands as a
validation error on the composer they are still looking at. Only
`$adapter->send()` moves.

#### The docblock, rewritten

The current comment does not merely go stale, it states the opposite of what
the code will do. Replacing it is part of the slice, not a follow-up:

```php
/**
 * Sends a message on a thread and records that it happened.
 *
 * Two halves, split at the wire. Everything that can be judged before the
 * message leaves — whether the firm is switched on for the channel, whether
 * the channel carries what is being sent, whether there is anything to send
 * at all — happens here, synchronously, and a refusal reaches the person who
 * wrote it as a validation error on the composer they are still looking at.
 * Handing the message to the transport happens in DeliverOutboundMessage, on
 * the queue.
 *
 * The message is therefore written and returned before it has actually gone,
 * and the timeline shows it straight away as sending. This deliberately
 * reverses the earlier rule that the timeline must never show a message the
 * customer has not got. That rule was guarding against a failure nobody
 * would ever see, and it predates Reverb: a send that fails now comes back
 * over the socket within seconds and says so in the timeline, next to a
 * retry. That is more than the synchronous version ever offered — it
 * survives the tab being closed, and it does not make the writer sit through
 * an SMTP handshake to find out.
 *
 * Channel-agnostic: which channel this goes out on is whatever the thread's
 * address speaks, and the adapter behind it does the rest.
 */
```

#### A consequence in `ComposeMessage` that must be decided, not discovered

`ComposeMessage` wraps resolution *and* the send in one transaction,
explicitly so that "if the message cannot go out, the person and address it
would have invented must not be left behind." Once delivery is queued, the
transaction commits before anything reaches the wire — so writing to a
mistyped number **does** leave a new customer and a new identity behind, and
then fails.

Accepted, and the comment there needs rewriting too. The rule existed to
avoid an invisible ghost customer created by a send nobody saw fail. Under
this slice that customer is not invisible: they hold one message, in the
timeline, marked failed, with the reason and a retry on it. A visible record
of an attempt is a better outcome than a silent rollback — and it is what
lets someone fix a typo and resend rather than retype the whole thing.

#### Checklist

- [ ] Migration: `messages.delivery_state` + `delivery_error` per the data
      model above.
- [ ] `SendOutboundMessage` split at the transport; all pre-wire refusals
      unchanged and still synchronous. Class docblock replaced with the text
      above.
- [ ] `App\Inbox\Jobs\DeliverOutboundMessage` (`ShouldQueue`): one job
      class for every channel — it takes a `Message`, resolves the adapter
      and calls `send()`. A `DeliverSms`/`DeliverEmail` pair would put
      channel knowledge back in the job layer, which is exactly what
      `ChannelAdapter` exists to prevent. On success it merges the returned
      `channel_data`, sets `delivery_state` to `sent` and records
      `message.sent`; on final failure it sets `failed` + `delivery_error`
      and records `message.send_failed` on the spine.
- [ ] **Per-channel queues, same job class**: dispatch `->onQueue()` named
      for the message's channel. One firm sending five 18 MB emails must not
      put every text in the system behind them — different lanes, one
      implementation.
- [ ] ⚠️ **Retries are classified, not blanket.** A flat `tries: 3` risks
      **double-delivery**: if the provider accepted the message and the
      response was lost in transit, retrying sends it twice and the customer
      gets the same text again with nothing on our side recording that it
      happened. So:
      - Retry only what can be known not to have been accepted — connection
        refused, timeout before handshake, 429, 5xx.
      - Fail immediately, no retries, on anything permanent — invalid
        recipient, rejected sender, 4xx. These never succeed, and retrying
        only delays telling somebody.
      - Record the provider's message id the instant it is known, and check
        for it before re-sending.
      - Whether the chosen provider offers an **idempotency key** is now a
        selection criterion — see `docs/email-plan.md` open question 1.
      The adapter classifies, because only it understands its provider's
      errors; the job asks it whether a failure is retryable.
- [ ] `BroadcastInboxUpdate::TYPES` gains `message.send_failed` — one line,
      because the push path is already built.
- [ ] `message.sent` moves into the job, so the event keeps meaning *it
      actually went out* rather than *it was accepted for sending*.
- [ ] `ComposeMessage`: transaction now covers resolution only; its
      "must not be left behind" comment rewritten per the section above.
- [ ] `POST /conversations/{conversation}/messages/{message}/retry`:
      tenant-scoped, refuses anything not in `failed`, re-dispatches **the
      same row** rather than writing a new one, so clicking retry three
      times leaves one message in the timeline and not three attempts.
- [ ] `DELETE /conversations/{conversation}/messages/{message}`: discards.
      Tenant-scoped, refuses anything not in `failed` — a `sent` message is
      not discardable and nothing is deletable. Sets `discarded`, records
      `message.discarded`, purges any attachments on it (they never went
      anywhere), and pushes so the bubble disappears in every open tab.
- [ ] ⚠️ **A stalled message must not look like a sending one.** `failed` is
      visible; `queued` forever is not. If the worker is dead — crashed,
      OOM-killed, never started after a deploy — every message sits at
      `queued` behind a cheerful sending indicator and no failure ever
      arrives, which is strictly worse than the synchronous behaviour this
      replaces. So a message still `queued` past `stalled_after_seconds`
      renders as **stalled**, with the retry affordance, computed at read
      time from `created_at`. This is the one thing that makes trusting the
      indicator safe.
- [ ] `web/`: the send mutation renders the returned message immediately —
      it is a real row with a real id, so this is not optimistic UI and
      there is nothing to reconcile or roll back. A `queued` bubble shows a
      sending indicator; a stalled one says so; a `failed` one shows the
      reason with **retry** and **discard** next to it; a `discarded` one is
      not rendered at all.
      Both transitions arrive over the existing socket, no new
      subscription. Existing send-then-assert specs keep working because the
      bubble appears *sooner*, not later.
- [ ] `docker-compose.yml`: a `queue-dev` service running
      `php artisan queue:work`, mirroring `scheduler-dev`. Prod is Laravel
      Cloud's own worker convention, so the `prod` profile is left alone per
      CLAUDE.md.
- [ ] ⚠️ **Worker poll interval is now user-visible latency.** `queue:work`
      on the database driver sleeps between empty polls (3s by default), so
      a text that used to be gone in 300 ms could sit as "sending" for
      several seconds. Run the dev worker with `--sleep=1`, and note in the
      Laravel Cloud runbook that this is a latency knob, not a tuning
      detail — the indicator makes the delay honest, not invisible.
- [ ] The **test stack pins `QUEUE_CONNECTION=sync`**, the same posture as
      `SMS_TRANSPORT=log`: the job runs inline, `delivery_state` is `sent`
      by the time the response returns, and Playwright needs no worker and
      stays deterministic. The async path is covered in PHPUnit instead —
      `Queue::fake()` on dispatch, plus the job's own success and
      final-failure paths, retry, discard, and — the ones worth writing
      carefully — a permanent failure that is not retried at all, and a
      transient one that is.
- [ ] Playwright: one spec that *does* exercise the pending state, by
      driving it from the failure side — a send that the log transport is
      made to reject renders as failed with retry and discard; the retry
      succeeds, and on a second failure the discard clears it from the
      timeline.
- [ ] `inbox.queue_sends` config, so this can be switched off in one place
      if queueing turns out to be the wrong call.
- [ ] Verify: `make unit`, `make test`.

### Slice 6 — Erasure deletes attachment bytes

Independent of every other slice — it touches only erasure and the
attachment strip, and can be pulled forward at any point. Scheduled here
because it is not what makes email attachments work, and it is not
email-specific: it covers the MMS and upload-link files that already exist.

- [ ] Migration: `message_attachments.purged_at`.
- [ ] `CustomerController::erase` deletes the stored object for every
      attachment on that customer's messages and stamps `purged_at`,
      keeping `filename`, `content_type` and `byte_size`. Traversal is the
      existing customer → identities → threads → messages path.
- [ ] A file that is already gone from the disk is not an error — stamp the
      row and move on. Erasure must not half-fail on a missing object.
- [ ] `AttachmentController` answers 410 for a purged row rather than the
      current 404-because-the-file-is-missing, so the difference between
      *deliberately removed* and *broken* is visible in the logs.
- [ ] `web/`: a purged attachment renders as a removed-file tile — name and
      size, no download, no thumbnail — instead of a tile whose image never
      loads.
- [ ] `da`/`en` i18n keys.
- [ ] Tests: erase a customer holding two attachments → both objects gone,
      both rows stamped, the messages themselves untouched; a purged
      attachment 410s; another firm's attachments are not touched by the
      traversal; erasing a customer with a missing object still completes.
- [ ] Verify: `make unit`, `make test`.

### Slice 7 — Inline images in the body (optional, deliberately last)

Separate because it is the only part with real XSS surface, and it should
be verified on its own rather than folded into a slice about files.

- [ ] `HtmlSanitizer` allows `<img>` with `src`, `alt`, `width`, `height`,
      and a scheme allowlist that permits **only** our own attachment path —
      no `data:`, no remote hosts (a remote image in a customer's mail is a
      tracking pixel that tells the sender exactly when the firm read it).
- [ ] On ingest, rewrite `cid:<id>` in the HTML body to the stored
      attachment's URL, matched on `content_id`. A `cid:` with no matching
      part is removed, not left pointing at nothing.
- [ ] The strip keeps hiding inline parts — they are now visible in the
      body, which is the whole point.
- [ ] Tests: a `cid:` image renders from our origin; an `<img>` pointing
      anywhere else is stripped; a `data:` URI is stripped; an unmatched
      `cid:` leaves no broken image.
- [ ] Verify: `make unit`, `make test`.

### Post-slices

- [ ] CLAUDE.md: attachments in both directions, the staging endpoint, the
      serving policy.

## Open questions

1. ~~**Erasure and attachment files.**~~ — **decided**: the bytes are
   deleted and the row survives as a tombstone. Slice 6. The one part still
   worth revisiting later is whether the retained `filename` is itself
   personal data often enough to scrub too.

2. ~~**A 20 MB send inside an HTTP request.**~~ — **decided**, and wider
   than the question asked: *every* send queues, on every channel, and the
   message appears immediately with a sending indicator. Slice 5. What is
   *not* settled inside that decision: whether three retries with backoff is
   right for mail (a 5xx from an SMTP relay is usually worth retrying; a
   rejected recipient never is), and whether a permanently failed send
   should notify anyone beyond the tab that sent it — the same question the
   upload-link slice left open about watchers, and probably one answer for
   both. The retry half of this is settled: failures are classified rather
   than blanket-retried, per slice 5.

3. **Virus scanning inbound.** The product will store arbitrary files from
   strangers and hand them to office staff on click. Nothing here scans
   them, and the forced-download policy in slice 1 protects the browser, not
   the desktop the file lands on. Out of scope for this plan; worth a
   ClamAV-shaped ticket before the first real inbound webhook is live.

4. **Rate limiting the staging endpoint.** It is authed and tenant-scoped,
   so the exposure is a firm filling its own bucket. Probably a
   `throttle:60,1` and nothing more, but the number should be picked rather
   than defaulted.

5. **Provider inbound shape** — folded into `docs/email-plan.md` open
   question 1. Whether attachments arrive as multipart parts (SendGrid
   Inbound Parse, Mailgun's fully-parsed route) or as authenticated URLs
   (Mailgun's stored route) changes nothing above binding decision 1: both
   fit `InboundAttachment`, one eagerly and one lazily.
