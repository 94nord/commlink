# Sager, tags and udsendelser — Implementation Plan

Ordered slices for **sager** (cases), **tags** grouped by **projekter**,
saved inbox **visninger**, and group sends (**udsendelser**). Same rules as
`docs/inbox-plan.md`: each slice independently shippable, verification at
the end, one slice worked to completion before the next.

The need comes from the first customer: work is organised in sager, and they
must be able to write to a group of people at once. **Invitationer is
shelved** — built through slice 7 of `docs/invitations-plan.md`, still a
module behind `Module::Invitations`, not extended further now. It is likely
to come back later as a layer on a sag.

The structure (sitemap, navigation, content priority, flows) is in
`.design/indbakke-sager-tags/INFORMATION_ARCHITECTURE.md`. This plan is the
build order and the binding decisions behind it.

Brainstormed 2026-12-17. The overriding requirement: **stay flexible — no
built-in workflow.** Nothing here gives a word, a tag or a status behaviour
of its own; the firm decides what its tags mean.

## Binding decisions

### Sager

1. **A sag is `CaseFile` in code** (`Case` is reserved in PHP; `Job` collides
   with queue jobs). Table `case_files`, foreign key `case_file_id`. The UI
   says "Sag" / "Sager"; the web route is `/cases`.
2. **A sag belongs to exactly one customer**, scoped to the corporation like
   everything else. It has a title, an optional case number (free text — it
   may later mirror Ordrestyring's), an optional address (prefilled from
   the customer, editable), and a status: **open or closed**. No phases, no
   dates, no owner. `externalRef()` + `HasExternalReference` (X2).
3. **Never required.** Customers, conversations and messages work exactly as
   today without a sag.
4. **A sag can belong to one projekt, directly** (changed 2026-12-17; it
   was "no projekt beyond a tag group"). `case_files.project_id`, optional,
   picked in the sag's dialog among open projekter; an archived one stays on
   the sags already in it. Deleting a projekt lets go of its sager, which
   stay. The sag list filters (`?project=`) and sorts by projekt, and each
   projekt on the tags page shows "n sager", linking there. A sag's projekt
   and its tags are separate: it may carry any tags, and its projekt's tags
   are not put on it.

### Tags and projekter

5. **One shared pool of tags per corporation.** A tag stands alone or
   belongs to one **projekt**.
6. **A projekt is a named group of tags that can be archived**, and the
   sager in it (decision 4). Archiving hides its tags from autocomplete, pickers and filters;
   records keep them and still show them. This is the defence against tag
   sprawl, the most reported pain in the tools we looked at. A projekt can
   be reopened.
7. **Tags go on customers and sager only.** Not on conversations or messages
   yet. The pivot is polymorphic (`taggables`) with a morph map, so adding a
   type later is a switch, not a remodel.
8. **A tag carries no behaviour.** No system tags, no colours that mean
   something, no rules — yet.
9. **Tags are never inherited.** A customer's tag says nothing about their
   sager, and the other way round.
10. **Autocomplete before create.** The picker shows existing tags, grouped
    by projekt, before it offers "Opret 'X'" (with a projekt picker or
    standalone). A name is unique within its projekt, and among standalone
    tags; "Afd. 12" may exist in two projekter.
11. **Everyone can create, rename, merge and delete** tags and projekter,
    since everyone is admin today (D2). Merging moves every use of A onto B
    and deletes A.

### The sag on a message

12. **The sag link sits on the message** (`messages.case_file_id`,
    nullable). Not on the conversation — one conversation per customer
    stays, and a customer may have several open sager. Not on the thread —
    SMS has one thread per number.
13. **Set when sending.** The composer shows "Vedrørende sag …": it
    suggests the customer's only open sag, asks when there are several, and
    can be cleared. Sending from the sag's own page sets it.
14. **Inbound replies inherit, where the channel makes it safe.** A new
    adapter capability, `ChannelAdapter::threadsAreTopics()`, is true for
    email (a thread is one subject) and false for SMS (one endless thread).
    Where it is true, an inbound message takes the `case_file_id` of the
    latest outbound message in its thread. Where it is false, the message
    gets no sag — **no guessing for SMS** in this plan. The core stays
    channel-blind: it asks the adapter, never checks the channel.
15. **Re-linking is a click** and moves nothing else: a message's sag can be
    changed or cleared; the message stays in its thread and conversation.

### Udsendelser

16. **An udsendelse is stored** (`Broadcast`): what was sent, by whom, to
    which tag, and each recipient with the message that went to them — so
    "who got it, who replied, who failed" can be answered.
17. **The sender picks a tag, then Kunder or Sager.** Kunder → one message
    per customer, no sag link. Sager → one message per sag, linked to it,
    so a customer with two matching sager gets two. One tag per udsendelse
    in this plan.
18. **The recipient list is frozen and shown before sending**, with rows
    that can be removed and a warning when a customer gets more than one
    ("3 kunder får 2 beskeder"). When the chosen side has no matches but the
    other does, say so ("14 sager har tagget — send til sagerne i stedet?").
19. **Each recipient gets their own message, never BCC**, on a **new email
    thread** (own subject, no `In-Reply-To`), sent from the firm's primary
    address through the inbox core — the path invitations already use
    (`SendOutboundMessage::deliver()`, one queued job per recipient).
20. **A send does not move a conversation.** `Conversation::showQuietly()`,
    as for invitations: not up the list, not into Afventer, not out of the
    archive. A reply does all of that as usual.
21. **Email only**, like everything that sends in bulk until an SMS provider
    exists. A recipient without an email is shown in the preview and
    skipped.
22. **Placeholders:** `{navn}`, plus `{sag}`, `{sagsnr}` and `{adresse}` when
    sending to sager — with only customers on the list they are neither
    offered nor accepted without a fallback. Unknown placeholders refuse the send (as invitations
    do).

### The inbox

23. *(Afventer was removed 2026-12-22: Åbne is the bare URL and the
    default.)* **Visninger replace the tabs.** A visning is a saved set of filters,
    **shared by the whole firm**, listed under Indbakke in the sidebar.
    Afventer, Åben and Arkiveret become built-in views (kept as
    `?view=open` / `?view=archived` / bare URL). Udsendelser is listed
    there too.
24. **The conversation pane gets a collapsible customer box** above the
    timeline: the customer's tags and open sager as chips; tags are set
    there.
25. **List rows show chips** — sag and tags, at most two then "+N".

## Data model

- `case_files` — corporation, customer (required), `title`, `reference`
  (nullable, the case number), `address` (nullable), `status`
  (`open`/`closed`), `closed_at`, `externalRef()`, timestamps. Deletable
  only while no message links to it; otherwise it is closed.
- `projects` — corporation, `name`, `archived_at`, timestamps.
- `tags` — corporation, `project_id` (nullable), `name`, timestamps.
  Uniqueness (decision 10) is enforced in the request, since a plain unique
  index treats every standalone tag's null `project_id` as distinct.
- `taggables` — `tag_id`, `taggable_type`, `taggable_id`, `created_by`
  (user, nullable), `created_at`. Primary key on the three. Morph map:
  `customer`, `case_file`.
- `messages.case_file_id` — nullable, `nullOnDelete`. `messages` carries no
  partial unique index, but check the SQLite rebuild note in `CLAUDE.md`
  before the migration anyway.
- `inbox_views` — corporation, `name`, `filters` (json: tag ids, channel,
  `case` has/none, status, search), `position`, timestamps.
- `broadcasts` — corporation, user, `audience` (`customers`/`case_files`),
  `tag_id` (nullable, `nullOnDelete`) plus `tag_name` snapshot, `subject`,
  `body`, `body_html`, `sent_at`, timestamps.
- `broadcast_recipients` — broadcast, customer, `case_file_id` (nullable),
  identity it went to, `message_id` (nullable until sent), `sent_at`,
  `failure`, `replied_at`.

Events on the spine (X1): `case_file.created|updated|closed|reopened|deleted`,
`project.created|renamed|archived|reopened|deleted`,
`tag.created|renamed|merged|deleted`, `tag.attached|detached` (subject: the
customer or sag), `message.case_linked`, `inbox_view.created|updated|deleted`,
`broadcast.sent`, `broadcast.recipient_sent|failed|replied`.

## Slices

### Slice 1 — Sager ✅ BUILT

- [x] `case_files` migration, `CaseFile` model, `Customer::caseFiles()`.
- [x] API: list (filter by status, customer), show, create, update, close,
      reopen, delete (refused once a message links to it). Tenant-scoped
      through `$request->user()->corporation`.
- [x] `web/`: "Sager" in the sidebar; `/cases` (open first, status filter),
      `/cases/:id` (title, number, address, status, customer link), "Ny
      sag" (also from the customer page, customer preselected, address
      prefilled).
- [x] The customer page lists the customer's sager.
- [x] Customer erasure: decide and implement what happens to their sager
      (see open questions).
- [x] Events.

**Verify:** `make unit`, `make test`.

Built 2026-12-17. `make unit` green (10 new tests in
`tests/Feature/CaseFiles/CaseFileControllerTest.php`); `make test` green for
`tests/e2e/cases.spec.ts`. Two failures in `tests/e2e/email.spec.ts` (the
composer not unfolding on click) are in code this slice does not touch.

How it turned out:
- Erasing a customer keeps their sager, closed and scrubbed (title
  "Erased case", no number or address); the soft-deleted customer hides
  them from `/api/cases` and makes them 404.
- `GET /api/cases` defaults to open sager; `status=closed|all` and
  `customer_id` filter. Deleting is not yet refused for a linked sag —
  that check arrives with `messages.case_file_id` in slice 3.

### Slice 2 — Tags and projekter ✅ BUILT

- [x] `projects`, `tags`, `taggables` migrations and models; a `HasTags`
      trait on `Customer` and `CaseFile`; morph map.
- [x] API: CRUD for projekter and tags, archive/reopen a projekt, merge two
      tags, attach/detach on a customer or sag, and bulk attach/detach for
      a list of ids.
- [x] `TagPicker` (autocomplete grouped by projekt, inline create) and
      `TagChip`.
- [x] Tags on the customer page and the sag page; tag filter and bulk
      tagging on `/customers` and `/cases`.
- [x] "Tags og projekter" at `/corporation/tags`: open projekter with their
      tags and usage counts, standalone tags, archived projekter collapsed;
      rename, merge, delete, archive.
- [x] Archived projekter' tags left out of pickers and filters, still shown
      on records.
- [x] Events.

**Verify:** `make unit`, `make test`.

Built 2026-12-17. `make unit` green (18 new tests in `tests/Feature/Tags/`).
`make test` caught one bug PHPUnit could not: the usage count in
`GET /api/tags` plucked `count(*)` by its expression, which PostgreSQL names
`count` — so the tag pool errored as soon as any tag was in use. Fixed with
an alias and checked against the dev PostgreSQL; `tests/e2e/tags.spec.ts`
has not been re-run since the fix (later slices run without the E2E cycle,
by request). The email-composer failure from slice 1 is still there.

How it turned out:
- **No morph map.** `taggables.taggable_type` holds the class name, as the
  rest of the schema does (the events table among them); `Tag::TAGGABLE_TYPES`
  maps the API's `customer` / `case_file` onto them.
- Name uniqueness (within a projekt, and among standalone tags,
  case-insensitive) is checked in `TagController`, not by an index.
- Erasing a customer detaches tags from them and from their sager.
- A tag in an archived projekt can't be attached (422) but stays on records;
  deleting a projekt deletes its tags.

### Slice 3 — The sag on a message ✅ BUILT

- [x] `messages.case_file_id` migration.
- [x] Composer: "Vedrørende sag …" — suggests the only open sag, asks among
      several, can be cleared. The API takes `case_file_id` and checks it
      belongs to the conversation's customer.
- [x] "Send besked" on the sag page opens the conversation's composer with
      the sag set.
- [x] Sag chip on messages in the timeline; change or clear it from the
      message.
- [x] The sag page lists its messages across channels, each opening its
      place in the conversation.
- [x] `ChannelAdapter::threadsAreTopics()`; inbound inheritance in
      `IngestInboundMessage` where it is true (decision 14).
- [x] Events.

**Verify:** `make unit` (inheritance on email, none on SMS), `make test`.

Built 2026-12-17. `make unit` green (11 new tests in
`tests/Feature/CaseFiles/CaseFileMessagesTest.php`); static checks green.
**Not run against the E2E stack**, and no Playwright spec added — by
request, slices from here on are built without the E2E cycle.

How it turned out:
- **No new adapter method.** Decision 14's `threadsAreTopics()` already
  exists as the `threadsByKey` capability (true for email, false for SMS);
  `IngestInboundMessage` asks that instead of growing a second name for the
  same fact.
- The composer's selector is labelled "Sag" (not "Vedrørende sag", which
  would collide with the thread selector's "Vedrørende"). It shows only
  while the person has an open sag; it suggests the one named by `?case=`
  (from the sag page), else the only open one, else none.
- "Send besked" on the sag page opened `/inbox/{conversation}?case={id}`, or
  `/inbox/new?customerId=…&caseId=…` when there is no conversation yet —
  `POST /api/conversations` takes `caseFileId` too. The button was removed
  2026-12-17: a sag gets its threads by linking them in the inbox. The URLs
  still work.
- Re-linking is `PATCH /api/conversations/{id}/messages/{message}` with
  `caseFileId` (or null); the chip under an SMS bubble or at the top of an
  email card opens a menu of the person's open sager. A message without a
  sag shows "Tilknyt sag" on hover.
- `GET /api/cases/{id}/messages` lists up to 200, newest first, with the
  conversation id; the sag page hides Delete once it has any (the server
  refuses with 422 regardless).

### Slice 4 — The inbox in the sidebar, chips and the customer box ✅ BUILT

- [x] Sub-items in the sidebar (the first): Indbakke → Afventer, Åben,
      Arkiveret with counts. The tabs above the list go. URLs unchanged.
      When folded to icons, Indbakke opens a small menu of its views.
- [x] List rows: sag and tag chips (two, then "+N"), channel icon.
- [x] Collapsible customer box above the timeline: tags (editable) and open
      sager as chips; collapsed to one line once the conversation has
      messages.

**Verify:** `make test`.

Built 2026-12-17. `make unit` green (2 new tests in
`tests/Feature/Inbox/ConversationViewsTest.php`); static checks green.
**Not run against the E2E stack.** The specs that clicked the old tabs
(`inbox.spec.ts`, `invitations.spec.ts`) and `auth.setup.ts` (which
expected the heading "Inbox") were updated to the sidebar, unverified.

How it turned out:
- `GET /api/conversations/counts` gives `awaiting` and `open`; Arkiveret has
  no count. The sidebar reads it under the `conversations` query prefix, so
  whatever refreshes the inbox refreshes the counts, plus the usual poll.
- The list's heading is now the view's name ("Afventer os", "Åbne",
  "Arkiveret"), since nothing above the list says which one is open.
- The row's sag chip is the sag of the conversation's **last message** —
  the one it is currently about — then the person's tags; two, then "+N".
  Conversation summaries carry `tags`.
- The customer box is folded whenever the conversation has messages (in
  practice always — a conversation exists only once something was said);
  folded, its one line lists the open sager and tags as text.
- Fixed in passing: `TagsField` invalidated a `conversation` query key that
  doesn't exist; it is `conversations`.

### Slice 5 — Udsendelser ✅ BUILT

- [x] `broadcasts`, `broadcast_recipients` migrations and models.
- [x] Recipient resolution: tag + audience → frozen rows; duplicates per
      customer flagged; customers without email listed as skipped; the
      "other side has matches" hint.
- [x] Rendering with placeholders (decision 22). Decide first whether the
      invitations' template renderer is extracted and shared, or a small
      one is written here (see open questions).
- [x] `POST /api/broadcasts/{id}/send`: one job per recipient, new thread,
      quiet, sag link when the audience is sager. Refusals before anything
      changes (no email address for the firm, no recipients, unknown
      placeholders); the row is locked so a double click sends once.
- [x] `replied_at` set by a listener on `message.received` for an inbound
      message in a recipient's thread; failure set from
      `message.delivery_failed`, as `FailBouncedInvitationRecipient` does.
- [x] "Del af udsendelse: …" chip on the message in the timeline.
- [x] `web/`: Udsendelser under Indbakke in the sidebar;
      `/inbox/broadcasts` (list with sent / replied / failed counts),
      `/inbox/broadcasts/new` (tag → audience → content → preview → send),
      `/inbox/broadcasts/:id` (recipients with status, each opening their
      conversation). "Send til gruppe" from a tag-filtered customer or sag
      list prefills the tag.
- [x] Events.

**Verify:** `make unit`, `make test` (the emails land in Mailpit).

Built 2026-12-17. `make unit` green (10 new tests in
`tests/Feature/Broadcasts/BroadcastTest.php`); `make test` green — all 63,
including the new `tests/e2e/broadcasts.spec.ts`, which covers slices 3–5
in the browser, the tags spec after slice 2's fix, and the two email specs
that failed after slice 1.

How it turned out:
- **Its own renderer** (`App\Broadcasts\BroadcastRenderer`), not the
  invitations' one (open question 4): invitations stay untouched.
- A broadcast is a **draft until `sent_at`**. `POST /api/broadcasts` (tag +
  audience) freezes the rows; the draft page edits subject/body, removes
  rows, then `POST …/send`. A draft can be discarded; a sent one is a record.
- **Sager means open sager.** A closed sag is finished work and is not
  written to.
- A person without email is a `skipped` row: listed, never sent to.
- Replies and bounces come off the spine in one listener,
  `TrackBroadcastRecipient` (`message.received`, `message.delivery_failed`);
  an out-of-office does not count as a reply.
- Udsendelser sits as the fourth sub-item under Indbakke; a list filtered to
  exactly one tag shows "Send til gruppe".
- Events also include `broadcast.created` and `broadcast.deleted` for drafts.
- **Changed after slice 6: recipients are picked, not read off a tag.**
  `/inbox/broadcasts/new` has two lists, customers and open sager, each
  filtered by tags and search, ticking into one set: a recipient is always
  a person, and a sag picked is that person about that sag. Lists mix
  freely; `POST /api/broadcasts` takes `customer_ids` + `case_file_ids`,
  and `POST …/{id}/recipients` adds more to a draft (anyone already on it
  is skipped). `audience` is now derived from the rows (`customers`,
  `case_files` or `mixed`) and only labels lists. Placeholders take a
  fallback, `{sag|jeres opgave}`, used where the value is empty; sending
  refuses `{sag}`, `{sagsnr}` or `{adresse}` without one while any row is
  about no sag. `tag_id`/`tag_name` stay only on older broadcasts; the
  "other side has matches" hint went with the tag.
- **Changed 2026-12-22: picking recipients saves nothing, and has no
  page of its own.** `/inbox/broadcasts/new` is the message straight away,
  with recipients added from the same panel a draft uses ("Send til gruppe"
  opens it, filtered). The picks live in the browser, with the rows from `POST /api/broadcasts/preview`. `POST /api/broadcasts`
  now takes the message too, and `send: true` to send at once — in one
  transaction, so a refused send leaves no draft. Leaving with unsaved
  changes, on a new broadcast or a saved draft, asks whether to keep it as a
  draft; that needed a data router in `main.tsx` (`useBlocker`).

### Slice 6 — Filters, search and visninger ✅ BUILT

- [x] Conversation list API filters: tag (via the customer's tags or the
      tags of sager its messages link to), channel, `case=has|none`.
- [x] Server-side search over name, addresses, case number and message
      text; the list's client-side name filter goes.
- [x] `FilterBar` above the list.
- [x] `inbox_views` migration, model and API; "Gem som visning" from the
      filter bar; rename, reorder, delete.
- [x] Firm views listed under Indbakke with counts, after the built-in
      ones; "Vis flere" past ten. URL `?view=v{id}`.
- [x] Events.

**Verify:** `make unit`, `make test`.

Built 2026-12-17. `make unit` green (7 new tests in
`tests/Feature/Inbox/ConversationFiltersTest.php`); new
`tests/e2e/inbox-views.spec.ts`.

How it turned out:
- **One filter definition**, `App\Inbox\ConversationFilters` (`rules`,
  `normalize`, `apply`), used by the list, by `GET /conversations/counts`
  (which now also returns `views: {id: count}`) and by stored visninger.
  The built-in views keep their old query words (`awaiting=us`,
  `status=archived`).
- Several tags mean AND, like the customer and sag lists. A tag matches the
  person *or* a sag one of their messages is about — not merely a sag they
  have.
- Search is a case-insensitive `LIKE` (`%`/`_` escaped) over name,
  addresses, case numbers and message bodies; no full-text index yet.
- A visning stores `{status, tags, channel, case, q}`; tags outside the firm
  are dropped on save. An archived visning gets no count, like Arkiveret.
- **The URL carries the filters.** A visning's sidebar link spells its
  filters out (`?view=v12&tag=3`), so the filter bar just edits the URL;
  when it no longer matches the saved set, "Gem ændringer i visning" appears.
  Rename, move up/down and delete sit in a menu beside the filter bar.
- Events: `inbox_view.created|updated|reordered|deleted`.

### After slice 6 — no sag selector in the composer

Built 2026-12-17, decided with the first customer in mind:
- The composer's sag selector is gone. A message is about a sag when sent
  from the sag's page (`?case=`, shown as a chip that can be dropped); the
  composer no longer suggests the person's only open sag. The "Link to
  case" offer under every message is gone too, and so is the sag chip on
  each message: the thread's sag picker and the sag's page show it. (`PATCH …/messages/{id}` still exists on the server.)
- **A thread can be linked to a sag** (`threads.case_file_id`), on any
  channel — SMS included, where the number's one thread then means the
  whole exchange. The picker sits above the timeline for the thread on
  screen, shown when the person has open sager or the thread already has
  one. Linking moves the thread's messages that are about no sag (or about
  the sag it had before); a message sent about another sag keeps it. New
  messages in the thread, both ways, inherit the link; taking it off lets
  the thread's messages go.
- **The sag page lists threads, not messages** (`GET /cases/{id}/messages`
  answers `summary` + `threads`). One row per thread that is linked to the
  sag or holds messages about it: title (subject, or "SMS · number"), the last
  message, "n af m beskeder om sagen" when only part of the thread is, and
  a link into the inbox narrowed to the thread. Above them one line: how
  many threads and the last contact. (Who was waiting, *Afventer os* or
  *Afventer kunden*, was shown too until 2026-12-22.)
- **Conversations carry no tags.** Tagging conversations was built and
  removed again the same day: tags belong to customers and sager only.
  Every place tags are shown and changed uses one control, `TagList`.

### Later, not planned yet

- Guessing the sag for inbound SMS (only open sag → most recent outbound
  sag in a window → none).
- Personal views and "Mine" (with ownership).
- Visible rules that set tags.
- Udsendelser over several tags, and by SMS.
- Invitationer as a layer on a sag.
- A sag as the field staff's entry point in `app/`.

## Decided questions

These were open while the plan was written; all were settled while the
slices were built (2026-12-17).

1. **Which slices ship before launch?** All six are built, so the cut no
   longer decides what exists — only what is switched on and shown to the
   first customer, which `docs/product.md` settles at launch.
2. **Customer erasure and sager.** The sager are **kept, closed and
   scrubbed**: title becomes "Erased case", case number and address are
   cleared, and their tags are taken off — so a message that pointed at a
   sag still does, but nothing personal survives on it
   (`CustomerController::destroy`).
3. **A reply that inherits a closed sag** is **linked, not reopened**.
   Reopening stays a decision a person makes.
4. **One template renderer or two.** **Two**: udsendelser have their own
   small `App\Broadcasts\BroadcastRenderer` (now with `{name|fallback}`),
   and the shelved invitations code is untouched.
5. **Is the case number unique per firm?** **No** — free text, not unique,
   until Ordrestyring makes it an identifier.
6. **Sager and tags as modules or core?** **Core**, for every firm; no
   `corporation_modules` entry.
