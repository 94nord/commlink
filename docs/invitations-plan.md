# Invitations — Implementation Plan

Ordered slices for **Invitationer**: a firm sends an invitation to one or
many recipients, and each recipient books a time through a personal link.
Same rules as `docs/inbox-plan.md`: each slice independently shippable,
verification at the end, one slice worked to completion before the next.

The first customer for this is a firm that inspects apartments: they invite a
list of residents, and each resident picks when an inspector can come by. The
module is built generic, though — the invitation is the reusable part, and
booking is only the first thing an invitation can ask for.

**Email only until the last slice.** SMS is added as slice 8, once a provider
exists; nothing before it may assume email is the only channel.

Brainstormed and grilled 2026-12-09. Open questions are at the bottom; none
block slice 1.

## Binding decisions

### The module

1. **Name: "Invitationer"** in the menu, and `Invitation` in code. UI and code
   use the same word. The recipient's page says "Book en tid". A
   per-firm menu label ("Inspektioner", "Besigtigelser") is a possible later
   slice, not part of the first version.
2. **Behind a feature flag: `Module::Invitations`.** The existing per-firm
   module mechanism (`corporation_modules`, `app:enable-module`), not Laravel
   Pennant — one mechanism for "what this firm has". The menu item is hidden
   when the module is off, **and** every endpoint refuses it server-side; a
   hidden menu is not a gate. Until slice 8 it also needs `Module::Email`,
   since email is the only way an invitation can go out.
3. **Two layers, kept apart.**
   - **The invitation** is generic: content, recipients, delivery. It knows
     nothing about booking.
   - **An action** is what the recipient's link asks them to do. Booking is
     the first; photo upload, approval of extra work or a question could follow.
     An action plugs in through an interface (`InvitationAction`) and a
     registry, the way channels do through `ChannelRegistry`. A new action is
     one new class; the invitation layer does not change.
4. **Content is written once and is channel-neutral.** A template with
   placeholders (`{navn}`, `{adresse}`, `{link}`, `{deadline}`, plus any an
   action adds, e.g. `{booket_tid}`) is rendered into a neutral value object,
   and each channel adapter decides the form: email gets a subject and a
   button; SMS, from slice 8, is short text with the link last. No invitation
   code knows which channels exist. A new channel is an adapter change only —
   which is exactly what slice 8 proves.

### The inbox

5. **Invitations ride on the inbox core, and the correspondence stays in the
   inbox.** Each invitation is sent through the existing compose/send actions,
   so it is an ordinary outbound email in the recipient's conversation, on an
   ordinary email thread. Booking, change and cancellation are written to the
   conversation as channel-less messages (`messages.conversation_id`,
   `channel` null — the mechanism `StoreUploadedPhotos` already uses), so the
   whole firm sees what happened in context. They are not counted as unread.
6. **Only a reply moves a conversation up the inbox.** Sending an invitation,
   a confirmation, and every booking, change or cancellation line are in the
   timeline but do not touch the conversation's position, and do not put it
   in Afventer. A send to 80 recipients must not bury the conversations people
   are answering. A reply from the recipient threads into the conversation and
   moves it up and into Afventer like any inbound mail. A cancellation is no
   exception: the firm sees it in the invitation's counts and in the
   Modtagere filter; if the recipient wants a new time, they reply.

### Recipients

7. **A recipient is a customer at an address.** The same customer may appear
   more than once in one invitation with different addresses (one person, two
   apartments) — each row has its own link and its own booking. The same
   customer at the same address is a duplicate and is skipped.
8. **Every recipient is a named customer with an address.** Recipients come
   from one of two places:
   - **The customer list.** A customer without an address must have one
     filled in on the recipient row before the invitation can be sent. That
     address is kept on the recipient only; the customer's own record is not
     changed.
   - **New rows**, typed or pasted from a spreadsheet: email, address and
     name, all three required. A row whose email is unknown becomes a
     customer with that name, `customers.address` set, and an email identity
     — **when the invitation is sent, not when the draft is saved** (decided
     2026-12-10): a draft that is deleted, or never sent, leaves nothing in
     the customer list. Until then the row keeps its name and email on the
     recipient. A row whose email already belongs to a customer
     (`Customer::findByEmail()`)
     uses that customer — shown as "Findes allerede: J. Hansen" — and changes
     neither their name nor their address; the row's address goes on the
     recipient only, as above.

   Since every recipient has a name, `{navn}` always resolves and needs no
   fallback, and the customer list (`Customer::scopeNamed`) needs no change.
9. **The visit address is snapshotted on the recipient**, prefilled from the
   customer and editable (apartment, floor, door), because the visit's address
   belongs to this invitation, not to the person.

### Booking

10. **The people being booked are `Staff`, not users.** `Staff` is already the
    bookable-time owner (`CLAUDE.md`), and an inspector needs no login. An
    invitation has one or more bookable staff.
11. **What is stored is rules and bookings; free times are computed.**
    - Rules: days with a window (10–17), breaks (12–13, for all days or one
      date), visit length, gap between visits, rounding, notice, deadline.
    - Bookings: real `starts_at`/`ends_at` on a staff member. A booking never
      points at a slot and never moves when rules change.
    - Free times are computed on read, per staff member: the window, minus
      breaks, minus **every** booking that person has (across all
      invitations, so nobody is double-booked between two running
      invitations), each booking padded by the gap. Each free stretch is
      packed with visits from its start.
12. **Rounding is chosen per invitation:** flydende (no rounding — free times
    adapt to the minute), kvarter (default), halv time or hel time. Rounding
    applies to the free times recipients see. A booking an admin places by hand
    can start on any minute.
13. **Pooled availability.** The recipient picks a time only. Their list is the
    union of free times across all bookable staff; on booking, the system
    assigns a free staff member — the one with the fewest bookings on this
    invitation, and on a tie the first in the invitation's staff list.
    Grouping bookings by address to save travel is a later optimisation; an
    admin can always move a booking to a specific person.
14. **Shared rules, per-staff exceptions.** The invitation's window and breaks
    apply to everyone; an exception can narrow them for one person ("Mads only
    Tuesday", "Lars off 14–15").
15. **Admins can change everything, at any time — also after sending.**
    - Rules can be edited after sending; free times adapt at once.
    - A recipient can be booked at a custom time and length; the free times
      around it adapt.
    - A booking that a rule change leaves outside the window **stays**, and the
      admin is warned ("2 bookinger ligger nu uden for tidsrummet") and moves it
      by hand. A booking is never removed automatically once a recipient has
      been told about it.
16. **No double booking, enforced twice.** Every booking write locks the staff
    member's row (`lockForUpdate`), which serializes bookings per person and
    works on both PostgreSQL and SQLite. PostgreSQL additionally gets an
    exclusion constraint on `(staff_id, tsrange(starts_at, ends_at))` (times are stored as UTC)
    (needs `btree_gist`) as the backstop, ignoring cancelled bookings.
17. **A time is identified by its start.** When a recipient clicks a time, the
    server checks it against a fresh computation. If it moved or was taken, the
    recipient gets the current list back with "tiderne er ændret — vælg igen".
18. **Live counts while creating and afterwards:** "3 inspektører · 96 tider ·
    80 modtagere", and a warning when there are fewer times than recipients.
    The count is a warning, never a block. It is computed by one server-side
    endpoint, so the form and the saved plan can never disagree.

### Time limits

19. **The recipient can book, change and cancel**, within the limits below.
    Cancelling frees the time at once and leaves them able to book again.
20. **Notice.** Set per invitation in whole hours, default 24, and 0 is
    allowed. A recipient cannot book a time that starts within the notice, nor
    change or cancel a booking that starts within it. Times in the past are
    never offered. An admin is never bound by the notice.
21. **The deadline is optional.**
    - **With a deadline:** a date and a time, defaulting to the end of the day
      before the first visit day. It may not lie after the last visit day; one
      after the first visit day is allowed, with a warning to the admin. After
      the deadline the recipient's page is read-only.
    - **Without one:** only the notice limits the recipient.
    - **`{deadline}`** is offered as a placeholder only when a deadline is
      set. An invitation whose text uses `{deadline}` without one cannot be
      sent, and the error points to the place in the text.
22. **An invitation closes on its own after the last visit day**, and can be
    closed by hand earlier. Closed means: links read-only, no free times
    shown, bookings kept. A closed invitation can be reopened.
23. **Only drafts can be deleted.** A sent invitation can be closed, never
    deleted.
24. **The link opens until 30 days after the last visit day.** After that the
    page says "Linket virker ikke længere" and the token is expired, like an
    upload link.

### Messages

25. **Confirmations are fixed Danish text** in the first version — the time,
    the address, a link to change it, and the firm's name — sent on booking,
    change and cancellation, on the invitation's email thread. Not editable per
    invitation; editable texts can come later.
26. **When an admin books, moves or cancels for a recipient**, the dialog has
    "Send besked til beboeren", ticked by default, sending the same fixed text.
    Unticking it is for when the arrangement was already made in a reply.
27. **No calendar files.** No `.ics` attachment and no "add to calendar" link.
28. **No message to the inspector** in the first version. The calendar in the
    app is their view; a daily agenda per inspector is parked with reminders.
29. **No reminders in the first version.** Reminders (to recipients who have
    not booked, before the deadline, before the visit) are to be brainstormed
    separately.
30. **The sender is the firm's primary email address**
    (`Corporation::primaryAddress()`), like everything else the inbox sends,
    so replies land in the right place. The recipient's page shows the firm's
    name, and its logo if it has one. A firm with no email address can build an
    invitation, but sending is blocked with "Firmaet har ingen e-mailadresse
    endnu" — the same empty state the inbox shows when a channel is missing.

### Other parts of the system

31. **A staff member with upcoming bookings cannot be deleted** — refused with
    "Flyt eller aflys hans 12 bookinger først", the same kind of rule as the
    last staff member being undeletable.
32. **Erasing a customer** cancels their upcoming bookings, freeing the times,
    and keeps their past bookings without a name. The recipient's address copy
    and token are erased with the rest.
33. **One invitation can have one recipient.** There is no separate "send
    booking link" flow and **no button in the inbox** for now: sending to one
    person is creating an invitation with one recipient. Recipients can also be
    added to an invitation after it has been sent.

### Time zones

Settled 2026-12-09.

34. **Everything is stored as UTC.** Date columns are plain `timestamp`s
    holding UTC. The `StoresDatesInUtc` trait converts any date to UTC when a
    model writes it, because Eloquent otherwise writes a Carbon in its own
    zone unconverted — an hour off, silently. Query bindings are not covered
    by the trait, so code comparing dates in SQL converts its input itself
    (as `BookTime` does). The trait is on the invitation models now; it can
    spread to the rest later.
35. **The zone lives on the firm** (`corporations.timezone`, default
    `Europe/Copenhagen`). A booking schedule copies it when created and keeps
    it, so changing the firm's zone never moves the times of an invitation
    already sent. Window and break times are wall-clock times in that zone,
    converted date by date, so summer time is handled per day.
36. **Times are always shown in the schedule's zone, never the browser's** —
    on the recipient's page, in the admin calendar and in emails. The visit
    happens at the apartment: a resident opening the link abroad still sees
    "kl. 10:00". The API sends ISO times with an offset plus the zone name,
    and `web/` formats them with `Intl` in that zone.
37. **What a client sends when booking.** A recipient's pick is the exact
    ISO time the list offered; the server compares instants. An admin's
    custom time is a local date and time (`date` + `time`), which the server
    reads in the schedule's zone — never converted in the browser, so an
    admin elsewhere, or a wrong clock, cannot move a booking.
38. **The notice is real hours.** 24 hours is 24 elapsed hours, so on the
    weekends summer time starts or ends it is 23 or 25 on the clock.
39. **Derived times are local.** The default deadline is 23:59 local time on
    the day before the first visit day; an invitation closes on its own at
    local midnight after the last visit day; the link expires 30 days after
    that midnight.
40. **Dates in emails** are written in Danish ("tirsdag 12. januar kl.
    10:00"), in the schedule's zone.

## Data model

- `invitations` — corporation, title, status (`draft` → `sent` → `closed`),
  content template (subject + body), action type, nullable deadline,
  `sent_at`, `closed_at`, created by.
- `invitation_recipients` — invitation, customer (null on a draft for a new
  person, who is created at send), the name and email such a row will be
  created from, the identity it went to, visit address (required to send),
  `token_hash` + encrypted `token` (the
  `UploadLink` pattern) with its expiry, status (`pending` → `sent` /
  `failed`), the message id it was sent as. One per customer and normalized
  address — enforced by `RecipientRows` rather than an index, since a
  draft's new rows have no customer yet. Booking state is read from
  `bookings`, not duplicated here.
- `corporations.timezone` — the firm's zone (default `Europe/Copenhagen`).
- `booking_schedules` — invitation, visit length, gap, rounding, notice in
  hours (default 24), timezone (copied from the firm's at creation).
- `booking_schedule_days` — schedule, date, window start, window end.
- `booking_schedule_breaks` — schedule, nullable date (null = every day),
  start, end.
- `booking_schedule_staff` — schedule, staff, position (the tie-break order).
- Per-staff exceptions are day and break rows with a `staff_id`: a person
  with days of their own works only those (narrowing a window or limiting
  them to one day); a person's own breaks come on top of the shared ones.
- `bookings` — schedule, recipient (unique among live bookings: one per
  recipient), staff, `starts_at`, `ends_at`, booked by (recipient or a user),
  `cancelled_at`. A cancelled booking is kept as history and ignored by the
  availability calculation and the exclusion constraint.

`Module` gains `Invitations`. `Module::addressType()` currently assumes every
module is a channel (only `app:enable-module` calls it); it becomes nullable,
with channel modules unchanged.

## UI

All Danish copy below is a suggestion. Every screen works at phone width
(375px) as well as desktop.

### Sidebar

"Invitationer" below "Indbakke", with a calendar icon, shown only when the
firm has the module.

### The list — `/invitations`

```
Invitationer                                        [+ Ny invitation]
[Aktive] [Kladder] [Lukkede]

Titel                     Deadline     Booket          Status
Inspektion, Vestergade 4  20. jan      ███████░░ 34/80  Sendt
Opgang C, Nørrebrogade    —            —                Kladde
```

The progress bar is booked out of recipients. A row opens the invitation (a
draft opens the form).

### Creating — `/invitations/new`

Four steps, with a summary that stays visible beside them on desktop and
collapses into a bar on a phone:

```
① Indhold  ② Tidsplan  ③ Modtagere  ④ Gennemse      ┌ Opsummering ─────┐
                                                     │ 3 inspektører    │
                                                     │ 96 tider         │
                                                     │ 80 modtagere     │
                                                     │ ✓ nok tider      │
                                                     │ Deadline 20. jan │
                                                     └──────────────────┘
```

1. **Indhold** — title (internal), email subject, body in the same rich editor
   the inbox composer uses. Placeholders are chips that insert at the cursor
   (`{navn}`, `{adresse}`, `{link}`, and `{deadline}` only when a deadline is
   set); the link renders as a button in the email. A live email preview
   beside it, for a sample recipient.
2. **Tidsplan** — dates (pick several); a window that applies to all days,
   overridable per day; breaks ("Frokost 12–13", all days or one date);
   visit length; gap; rounding as a segmented control
   (Flydende · Kvarter · Halv time · Hel time); notice in hours ("Varsel",
   default 24); an optional deadline ("Svarfrist", off by default — switching
   it on prefills the end of the day before the first visit day). Inspectors
   as a multi-select of staff, ordered, each with a collapsible "Undtagelser".
   Below it, a compact preview per day showing the free times the rules
   produce, so the effect of a break or a gap is visible before anything is
   saved.
3. **Modtagere** — two tabs:
   - **Fra kundelisten:** search and tick. A ticked customer without an
     address gets an address field that must be filled in.
   - **Nye modtagere:** a table with E-mail · Adresse · Navn, all required.
     Rows can be typed, or pasted from a spreadsheet (one per line, columns
     separated by tab or semicolon). An email that already belongs to a
     customer shows "Findes allerede: J. Hansen"; an invalid row or a
     duplicate (same customer and address) is flagged and left out.

   Every recipient's address is editable on the row (apartment, floor, door).
   The summary turns amber when there are fewer times than recipients.
4. **Gennemse** — the summary in full, the email as one recipient will see it,
   and two buttons: "Gem som kladde" and "Send til 80 modtagere" (a confirm
   dialog says it cannot be unsent). Sending is blocked, with the reason,
   while a recipient lacks an address, `{deadline}` is used without a
   deadline, or the firm has no email address.

### After sending — `/invitations/{id}`

```
Inspektion, Vestergade 4                    Sendt · Deadline 20. jan  [⋯]
┌──────────┬────────────┬──────────┬───────────────┐
│ Booket   │ Ikke svaret│ Aflyst   │ Ledige tider  │
│ 34 / 80  │ 44         │ 2        │ 62            │
└──────────┴────────────┴──────────┴───────────────┘
[Kalender] [Modtagere] [Tidsplan] [Indhold]
```

The `⋯` menu: Tilføj modtagere · Luk invitation (Genåbn when closed). A draft
also has Slet.

**Kalender** (the default tab):

```
◀ Tirs 14. jan ▶                              [+ Book custom tid]
          Mads                    Lars
10:00  ┌ Jensen, 2. tv ┐      ┌ Hansen, st. th ┐
       └───────────────┘      └────────────────┘
10:45  ┄ ledig ┄              ┌ Nielsen, 1. th ┐
11:30  ┄ ledig ┄              └────────────────┘
12:00  ░░ frokost ░░          ░░ frokost ░░
```

- One column per inspector; bookings as blocks, free times as dashed rows.
- Clicking a free time books a recipient there: a picker of recipients who
  have not booked.
- "Book custom tid" opens a dialog: recipient, inspector, start, length. The
  free times around it re-flow when it is saved.
- Clicking a booking opens a panel: recipient, address, booked by, and
  Flyt · Skift inspektør · Aflys · **Åbn samtale**.
- Every admin booking, move and cancellation has "Send besked til beboeren",
  ticked by default.
- A banner lists bookings a rule change left outside the window.
- On a phone the columns become one list per day, grouped by inspector.

**Modtagere:**

```
Navn            Adresse           Status       Tid            Inspektør
Jensen          Vestergade 4, 2tv Booket       14/1 10:00     Mads    [Samtale]
Ole Madsen      Vestergade 4, 3th Ikke svaret  —              —       [Samtale]
Nielsen         Vestergade 4, 1th Aflyst       —              —       [Samtale]
```

Filter by status. "Samtale" opens the recipient's conversation in the inbox.
A failed send shows as "Fejlet" with the reason.

**Tidsplan:** the step-2 form, editable. Saving shows what the change does
first: "Giver 6 færre tider · 2 bookinger ligger uden for tidsrummet".

**Indhold:** the email as sent, read-only. Recipients added later get the
same content.

### The recipient's page — `/b/{token}`

Public, no login, built phone-first. The firm's name, and logo if it has one,
at the top.

```
Firmanavn ApS
Inspektion af din lejlighed
Vestergade 4, 2. tv · Svar senest 20. januar

  Tirs 14/1   Ons 15/1   Tors 16/1
  ┌───────┐ ┌───────┐ ┌───────┐
  │ 10:00 │ │ 10:45 │ │ 13:15 │
  └───────┘ └───────┘ └───────┘

                         [Book 10:00]
```

- "Svar senest …" only when there is a deadline.
- After booking: a card "Din tid: tirsdag 14. januar kl. 10:00" with
  **Skift tid** and **Aflys** — both hidden, with "Kontakt os for at ændre",
  once the booking is within the notice.
- A time taken meanwhile: "Tiden er netop blevet taget — vælg en anden", with
  the fresh list.
- After cancelling: the times again, to book anew.
- After the deadline, or when the invitation is closed: the booking (or "Du
  har ikke booket en tid") and "Kontakt os for at ændre", with no buttons.
- An expired or unknown link: a plain "Linket virker ikke længere".

### The inbox

The correspondence is found where it always is: the recipient's conversation.

- **The invitation** appears in the timeline as the outbound email it is,
  with a chip above it: "Invitation · Inspektion, Vestergade 4", linking to
  the invitation.
- **What happens to the booking** appears as system lines in the same
  timeline: "Booket tirsdag 14. jan kl. 10:00 · Mads", "Ændret til …",
  "Aflyst", and the same for admin changes ("Flyttet af Sebastian"). They are
  not unread, do not move the conversation and do not put it in Afventer.
- **A reply** to the invitation email threads into the conversation, moves it
  up and lands it in Afventer — so "kan ikke den dag" is answered from the
  inbox, and the chip leads to the calendar to book them by hand.
- **The customer's page** gets an "Invitationer" card listing this
  person's invitations and their booking, with links. It is shown only with
  the module. (First built as a side panel beside the conversation; moved
  to the customer on 2026-12-14 because it took too much room there.)

## Slices

### Slice 1 — Module, menu and empty page ✅ BUILT (suites not yet run)

- [x] `Module::Invitations`; `addressType()` nullable for non-channel
      modules; `app:enable-module invitations` works and skips the address
      warning.
- [x] Route middleware that refuses every invitations endpoint when the
      module is off (404, so the feature is not advertised).
- [x] `GET /api/user` includes the corporation's enabled modules.
- [x] `web/`: an "Invitationer" sidebar item, shown only with the module;
      an empty list page.
- [x] `_test/module` can toggle it; PHPUnit for the gate; Playwright for the
      menu appearing and disappearing.

**Verify:** `make unit`, `make test`. Built 2026-12-09 with static checks
(`php -l`, Pint, `tsc`, ESLint) and checked by hand in the dev stack — the
menu appears and disappears, `/invitations` redirects and the API answers 404
when the module is off. `tests/Feature/InvitationsModuleTest.php` and
`tests/e2e/invitations.spec.ts` are written but have not been run yet.

### Slice 2 — The booking engine (domain only, no UI) ✅ BUILT (suite not yet run)

- [x] Migrations for schedules, days, breaks, schedule staff and bookings;
      the exclusion constraint on PostgreSQL only, behind a driver check, and
      ignoring cancelled bookings.
- [x] A pure availability calculator: rules + bookings + now in, free times
      per staff member out. Gap, breaks (all days and per date), per-staff
      exceptions, rounding (flydende / 15 / 30 / 60), notice, nothing in the
      past.
- [x] Pooled availability: the union across staff, one entry per start.
- [x] `BookTime` action: verifies the start against a fresh computation,
      locks the staff row, assigns the least-booked free staff member (tie:
      list order), enforces one live booking per recipient; changing a time is
      an update in the same transaction. `CancelBooking` frees the time. Both
      enforce the notice for recipients and skip it for admins.
- [x] Counts: free times, booked times, total.
- [x] Deleting a staff member with upcoming bookings is refused.
- [x] PHPUnit, heavily: re-flow around a custom booking, a booking outside a
      shortened window survives, a staff member busy in another invitation is
      not offered, concurrent bookings of the same time, a cancelled time is
      offered again, notice at the boundary, rounding at each step, the
      tie-break.

**Verify:** `make unit`. Built 2026-12-09, checked with `php -l` and Pint,
and migrated on the dev PostgreSQL (the exclusion constraint is in place).
`tests/Unit/Invitations/AvailabilityCalculatorTest.php` and
`tests/Feature/Invitations/BookingTest.php` are written but have not been
run yet.

What it added beyond the list above:
- `invitations` and `invitation_recipients` tables already exist (the
  bookings need something to hang off); their API and UI are slice 3.
- `App\Invitations\Booking\`: `AvailabilityCalculator` (pure),
  `Availability` (feeds it from the database), `BookTime` (`asRecipient` /
  `asAdmin`) and `CancelBooking`. Refusals are `ValidationException`s.
- Events `booking.created`, `booking.changed` and `booking.cancelled` are
  recorded now; the conversation lines for them are slice 5.
- Free times are packed from the start of each free stretch and filtered by
  "now + notice", so the times on offer do not shift as the clock moves.
- An admin booking is refused only when it overlaps one of that person's
  other bookings; it may lie outside the window and ignores the gap.

### Slice 3 — Creating an invitation (draft) ✅ BUILT (suites not yet run)

- [x] `InvitationAction` interface + registry; booking as the first action.
- [x] The channel-neutral content object and email rendering (preview only in
      this slice; nothing is sent); `{deadline}` only with a deadline.
- [x] Recipients from customers (an address required on the recipient when
      the customer has none), and new rows (email, address and name required)
      resolved with `Customer::findByEmail()`: an existing customer is used
      untouched; an unknown email stays a name + email on the recipient until
      the invitation is sent (slice 4 creates the customer). Duplicates
      (customer + address) skipped.
- [x] API: create/update/delete a draft; recipients; bookable staff; the
      schedule with notice and optional deadline (and its validation); a
      preview endpoint returning counts, the per-day free times and the
      rendered email.
- [x] `web/`: the list page and the four-step form (see UI), including the
      spreadsheet paste. Saved as a draft.
- [x] Events: `invitation.created`, `invitation.updated`,
      `invitation.deleted`.

**Verify:** `make unit`, `make test`. Built 2026-12-10: static checks
(`php -l`, Pint, `tsc`, ESLint, Prettier, `npm run build`) are green, the
migration runs on the dev PostgreSQL, and the whole form was walked through by
hand in the dev stack — content with placeholder chips, two visit days with a
break, an inspector, a deadline defaulting to the day before, a customer from
the list, pasted rows marked existing / duplicate / invalid, a server refusal
of the invalid row, saving, reloading the saved draft, the review with the
rendered email, and deleting it. No customer was created by any of it.
`tests/Feature/Invitations/InvitationDraftTest.php` and the slice-3 part of
`tests/e2e/invitations.spec.ts` are written but have not been run yet.

How it turned out:
- API: `GET/POST /api/invitations`, `GET/PUT/DELETE /api/invitations/{id}`
  (saving and deleting only while a draft), `POST /api/invitations/preview`
  (computes from the form as sent, nothing written; a saved draft passes
  `invitation_id` for its timezone) and `GET /api/invitations/options`
  (staff, placeholders, timezone, whether the firm has an email address).
- A draft is saved whole every time: schedule rows and recipient rows are
  replaced. Safe only because a draft has no bookings or links.
- `App\Invitations\Actions\` (interface, `BookingAction`, registry bound in
  `AppServiceProvider`), `App\Invitations\Content\` (`InvitationRenderer`,
  `RenderedInvitation` with `{link}` left as a marker,
  `EmailInvitationFormatter` turning it into a button — appended when the
  text has no `{link}` — and `DanishDates`), `App\Invitations\Drafts\`
  (`SaveDraft`, `DraftPreview`, `RecipientRows`).
- Booking adds no placeholders after all: `{booket_tid}` belongs in the
  confirmation, which is fixed text in v1.
- Preview warnings: too few times, deadline after the first visit day,
  `{deadline}` without a deadline, unknown placeholders, recipients missing
  an address, and no email address for the firm.
- `web/`: `/invitations` (tabs Aktive · Kladder · Lukkede), `/invitations/new`
  and `/invitations/:id/edit`. The summary sits beside the steps from `xl`,
  above them below that. The inbox composer gained an optional `onSubmit`
  (Enter is a new paragraph without it), `onChange` and `insertText`.

For slice 4: an email whose owner is an *unnamed* customer (somebody who
wrote in and was never named) is treated as a new person by `RecipientRows`.
Creating the customer at send must fold into that unnamed customer
(`MergeCustomers`) rather than collide with the identity.

### Slice 4 — Sending (email) ✅ BUILT (suites not yet run)

- [x] A queue worker in the dev stack (none runs today, although
      `QUEUE_CONNECTION=database`); the test stack stays `sync`.
- [x] Sending blocked while a recipient lacks an address, `{deadline}` is used
      without a deadline, or the firm has no email address.
- [x] New people on the invitation become customers (name, address, email
      identity), folding into an unnamed customer who already holds the email.
- [x] One job per recipient: token, rendered content, sent from the firm's
      primary email address through the inbox core as an email on its own
      thread, so it lands in the conversation without moving it (decision 6).
      Status per recipient; a failed send is visible, not silent.
- [x] The invitation chip on the message in the inbox timeline.
- [~] Recipients added after sending are sent on add — the mechanism is
      there (`SendInvitation::dispatchFor()`), the way to add one is slice 6.
- [x] Events: `invitation.sent`, `invitation.recipient_sent`.

**Verify:** `make unit`, `make test` (the emails land in Mailpit).

Built 2026-12-10: static checks are green, the migration runs on the dev
PostgreSQL, and a real send in the dev stack went through `queue-dev` into
Mailpit — subject and name filled in, the deadline in Danish, the button,
and a text part carrying the link's address. The new person became a
customer, and their conversation got the message without a time or an
Afventer clock. `tests/Feature/Invitations/SendInvitationTest.php` and the
sending test in `tests/e2e/invitations.spec.ts` are written but not run.

How it turned out:
- **Showing a quiet conversation (decided 2026-12-10).** The inbox lists only
  conversations with a last message. A conversation that holds nothing but
  an invitation *is* listed: `Conversation::showQuietly()` sets
  `last_message_id` only when there is none, and leaves `last_message_at`
  and `awaiting_since` alone, so it sorts below every conversation with real
  activity, under Åbne and not Afventer. A conversation that already had
  messages is not touched at all.
- `SendOutboundMessage::deliver()` is the one change to the inbox core: it
  sends content the system composed itself, with `quiet` for the above.
  `handle()` still sanitizes what a person typed and calls it. An
  invitation's HTML cannot go through the sanitizer — it strips the button's
  styling — and its plain text cannot be derived from the HTML, which would
  keep the button's label and lose its address; the formatter builds both.
- `POST /api/invitations/{id}/send` (`App\Invitations\Sending\SendInvitation`)
  refuses, before anything changes: a non-draft, email not available to the
  firm ("Firmaet har ingen e-mailadresse endnu" when it has no address), no
  recipients, a missing address, a customer from the list with no email,
  `{deadline}` without a deadline, and unknown placeholders (they would reach
  every recipient as literal braces). The invitation row is locked, so a
  double click sends once.
- New people become customers at send. An email owned by an *unnamed*
  customer names that customer rather than merging: they keep the
  conversation they started, and no second customer appears. The same new
  person on two rows becomes one customer.
- `App\Jobs\SendInvitationToRecipient`, one per recipient, dispatched after
  commit: mints the token (kept across retries), expiring 30 days after
  local midnight following the last visit day; starts a new email thread
  with the rendered subject from the primary address; sends quietly.
  Recipient columns `sent_at` and `failure` were added. A refusal fails at
  once, a transport error is retried three times on a real queue; inline
  (PHPUnit, the test stack) it is marked failed straight away rather than
  failing the whole send. Events: `invitation.sent`,
  `invitation.recipient_sent`, `invitation.recipient_failed`.
- `queue-dev` in the dev Compose profile runs the worker; it must be
  restarted after PHP changes. The test stack pins `QUEUE_CONNECTION=sync`.
- The timeline's messages carry `invitation: {id, title}`, shown as an
  "Invitation: …" chip — not a link yet, since the invitation's own page is
  slice 6.
- `web/`: "Send invitation" on the review step saves first, then sends,
  after a confirm dialog; refusals come back as the form's errors, on the
  step they belong to. The list shows "N fejlede" on an invitation with
  failed recipients. The preview warns about customers with no email.

### Slice 5 — The recipient's page ✅ BUILT (suites not yet run)

- [x] Public API by token (no session): the invitation, free times grouped by
      day, the recipient's current booking; book, change, cancel — within the
      notice and the deadline.
- [x] Read-only after the deadline or when closed; "Linket virker ikke
      længere" once the token has expired.
- [x] The fixed confirmation email on booking, change and cancellation, on the
      invitation's thread.
- [x] A channel-less message in the conversation for each of them, not unread
      and not moving the conversation; events `booking.created`,
      `booking.changed`, `booking.cancelled`.
- [x] `web/`: the public page at `/b/{token}` (see UI), phone-first, with the
      firm's name and logo.
- [x] Playwright: book, change, cancel and book again, a taken time refused
      with the fresh list, the buttons gone within the notice, the page
      read-only after the deadline.

**Verify:** `make unit`, `make test`.

Built 2026-12-11: static checks are green. Walked through by hand on a
phone-sized viewport in the dev stack, on the invitation sent in slice 4's
smoke test: booked 10:45, moved it to 13:00, cancelled it, and opened a dead
link. Each step's confirmation landed in Mailpit on the invitation's thread,
and each line landed in the conversation without moving it.
`tests/Feature/Invitations/BookingPageTest.php` and
`tests/e2e/booking.spec.ts` are written but not run.

How it turned out:
- Public API, rate limited 30/min like the upload page: `GET /api/b/{token}`,
  `POST` and `DELETE /api/b/{token}/booking`, `GET /api/b/{token}/logo`.
  The `bookingLink` binding (`InvitationRecipient::findByToken()`) answers one
  404 for an unknown token, an expired one, a draft, and a firm with the
  module switched off.
- The page is told the firm's name and logo, the visit address, the zone,
  the visit length, the notice, the deadline, its own booking and the free
  times. It is **not** told the recipient's name or the invitation's title,
  which is the firm's own label, so a forwarded link gives away as little as
  possible.
- `App\Invitations\Booking\RecipientBooking` puts the recipient-only rules
  on top of `BookTime`/`CancelBooking`: states `open`, `after_deadline`,
  `closed`, and nothing can be changed outside `open`. The rules every
  booking obeys stay where they were.
- The line in the conversation is a channel-less message with direction
  `outbound`, so it is never counted unread. It carries
  `channel_data.source = invitation_booking` with the facts, and the timeline
  API exposes it as `bookingNotice`, so `web/` says it in the reader's
  language. `body` is the Danish fallback. It is shown quietly, like the
  invitation.
- `App\Jobs\SendBookingConfirmation` sends the fixed Danish text (greeting,
  what happened, time, address, link, sign-off with the firm's name) on the
  invitation's thread, quietly. A confirmation that fails does not undo the
  booking.
- `_test/booking-link` sends a real invitation and returns the link, with
  options for a booking within the notice, after the deadline, or closed.
- `web/`: `/b/:token`, its own shell like `/u/:token`. A taken time comes back
  as "Tiderne er ændret — vælg igen" with the list fetched again; the
  recipient's own time is struck through in the list while they choose a
  new one.

### Slice 6 — Managing an invitation ✅ BUILT (Tidsplan's suites not yet run)

- [ ] The detail page: header, counts, Kalender, Modtagere, Tidsplan,
      Indhold (see UI).
- [x] Calendar: book a recipient on a free time or at a custom time and
      length; move; move to another inspector; cancel — each with "Send
      besked til beboeren", ticked by default.
- [x] Edit the rules after sending, with the effect shown before saving and
      the out-of-window banner after.
- [x] Add and remove recipients after sending.
- [x] Close and reopen by hand; close on its own after the last visit day
      (scheduled).
- [x] Erasing a customer cancels their upcoming bookings and keeps past ones
      without a name.
- [x] Events for every admin change, shown in the recipient's conversation.

**Verify:** `make unit`, `make test`.

Split in two (2026-12-11): this first half is the page and everything on it
except the calendar and the editable schedule. Its suites
(`tests/Feature/Invitations/ManageInvitationTest.php`,
`tests/e2e/invitation-page.spec.ts`) have run green, and so have the
calendar's (`InvitationCalendarTest.php`, `invitation-calendar.spec.ts`).
None of it has been walked through by hand.

How the first half turned out:
- **Removing a recipient marks the row `removed`** (decided 2026-12-11)
  rather than deleting it: their link stops working, a live booking is
  cancelled and its time freed, and the invitation email in their
  conversation keeps its chip. Nothing is sent to them, since the link a
  message would carry no longer opens. A removed recipient is not counted,
  can be added again, and is skipped by a send job still queued for them.
  The conversation gets a line ("Sebastian fjernede Ole Madsen fra
  invitationen …") with the user as `actor`.
- `App\Invitations\Booking\BookingLines` is the one writer of those lines
  now, for the recipient's own changes (`RecipientBooking`) and the firm's.
  `channel_data.actor` names the user; `starts_at` may be null.
- **Adding recipients** (`App\Invitations\Managing\AddRecipients`) takes
  the form's rows and resolves them with `RecipientRows`, with the
  invitation's current recipients put in front so someone already on it at
  the same address is a duplicate. Each new one is sent at once with the
  content as it stands. A closed invitation refuses; reopen it first.
  `SendInvitation` shares its email-channel check, its recipient checks and
  `resolveCustomer()` for this.
- **Closing** (`InvitationClosing`): by hand, and hourly by
  `app:close-finished-invitations` once local midnight after the last visit
  day has passed. Reopening stores `reopened_at`, and an invitation reopened
  after its last day is not closed again by the schedule.
- **Erasing a customer** (`EraseCustomerFromInvitations`, called from
  `CustomerController::destroy()` whether or not the module is on): upcoming
  live bookings are cancelled; past ones stay. The recipient rows lose the
  customer link, the address, the name and email, and the token.
- The invitation API adds `counts` (recipients, booked, not answered,
  cancelled, failed, free) and per recipient `booking_state`, `booking`
  (times and inspector) and `conversation_id`. "Ledige tider" counts what
  recipients can still book, from now plus the notice.
- `web/`: `/invitations/:id`, reached from the list and from the chip on
  the invitation email in the inbox. Tilføj modtagere reuses the form's
  recipient step in a dialog.

How the calendar turned out (second half, part one):
- `GET /invitations/{id}/calendar?date=` is one day
  (`App\Invitations\Managing\InvitationCalendar`): a column per
  inspector with their windows, breaks, this invitation's bookings, what
  they are booked for on other invitations (shown as "Optaget", unnamed)
  and their free times. Free times are the admin's — from now, without the
  notice. Its days are the visit days plus any day this invitation has a
  booking on, and it opens on the first of them from today. An inspector
  taken off the schedule keeps a column on days they still hold bookings.
- `App\Invitations\Managing\AdminBooking` books (`POST .../bookings`),
  moves (`PUT .../bookings/{id}`, also to another inspector; the length is
  kept unless given) and cancels (`POST .../bookings/{id}/cancel`). The time
  is a local `date` + `time`. An admin is bound by neither notice, deadline,
  window nor a closed invitation — only by no double booking. A removed
  recipient cannot be booked.
- Each change writes a line (`admin_created`/`admin_changed`/
  `admin_cancelled`, naming the user) and, unless `notify` is false, sends
  the same fixed confirmation a recipient gets. Moving to another inspector
  at the same time therefore says "Din tid er flyttet" with the same time.
- `web/`: Kalender is the page's first tab; Flyt and Skift inspektør are
  one dialog. On a phone the grid becomes a list per inspector.
- A booking can be dragged in the grid to another time or inspector (native
  HTML5 drag, snapped to 5 minutes, kept inside the hours shown). The drop
  opens the same move dialog prefilled, so the customer message is still a
  choice; an inspector off the schedule takes no drop. Phones keep Flyt.

How Tidsplan turned out (second half, part two):
- `PUT /invitations/{id}/schedule` (`App\Invitations\Managing\EditSchedule`)
  saves the rules and the deadline, validated as the draft form's schedule
  part (`InvitationScheduleRequest`); `ScheduleWriter` is the one writer of
  a schedule's rows, for drafts too. Bookings never move.
- `POST .../schedule/preview` answers `free_before`, `free_after` (from now
  plus the notice, as the header counts) and the bookings that would be
  outside; the tab shows it in a dialog before saving.
- **Outside the window** (`OutsideWindow`): an upcoming live booking whose
  inspector is off the schedule, that no window of theirs on that date holds
  whole, or that runs into a break of theirs. The invitation API lists them
  as `outside_bookings`; the page shows a banner above the tabs until they
  are moved or the rules cover them again.
- Moving the last visit day moves when the links expire (30 days after).
- The deadline cannot be removed while the text uses `{deadline}`, since
  recipients added later would get it blank.

### Slice 7 — Invitations on the customer ✅ BUILT (suites not yet run)

- [x] An "Invitationer" card on the customer's page: this person's
      invitations, their booking, links to each. Only with the module.

**Verify:** `make unit`, `make test`.

How it turned out:
- **On the customer, not in the inbox** (decided 2026-12-14): a side panel
  beside the conversation was built first and took too much room, so the
  card is a compact list under the addresses on the customer's page
  (`web/src/pages/invitations/customer-card.tsx`). The inbox is untouched.
- `GET /customers/{id}/invitations`
  (`CustomerInvitationController`, behind `module:invitations`) lists
  the person's recipient rows on sent invitations, newest first — one per
  address, since one person can be on one invitation twice — with the
  booking state and time. Its own endpoint, so the customer API knows
  nothing of invitations.
- `InvitationRecipient::bookingState()` now holds the booked / cancelled /
  not answered rule the invitation page and the card share.

### Slice 8 — SMS

Waits on an SMS provider (`docs/provider-analysis.md`); until then it can be
built against the `log` transport.

- [ ] SMS rendering of the content: a short text with the link last, and an
      optional separate SMS text on the invitation.
- [ ] New recipient rows with a phone number instead of (or as well as) an
      email, resolved the way emails are.
- [ ] Which channel when a recipient has both (open question 1).
- [ ] Confirmations over SMS for recipients invited by SMS.
- [ ] `Module::Invitations` no longer requires `Module::Email` alone: either
      channel module is enough.

**Verify:** `make unit`, `make test`.

### Later, not planned yet

- Reminders, and a daily agenda per inspector (brainstorm first).
- Editable confirmation texts.
- Grouping bookings by address in the pool to save travel.
- A per-firm menu label ("Inspektioner").
- A "send booking link" button in the inbox.
- Letting the recipient choose the inspector.
- More actions than booking.

## Open questions

1. **Which channel when a recipient has both a phone and an email?**
   (Slice 8.) Primary address type, both, or the admin's choice per
   invitation.
2. ~~**Consent for new recipients.**~~ Settled 2026-12-11: the firm is the
   data controller with its own legal basis for contacting its recipients;
   Commlink is its processor, under a data processing agreement signed with
   each firm. No consent capture in the product (`docs/product.md` → "First
   customer and launch scope").
3. ~~**Production delivery is blocked on the provider choice.**~~ Settled
   2026-12-11: email goes through Mailgun's EU region, decided separately
   from SMS. Bounces mark a recipient Failed, and auto-replies don't move a
   conversation (`docs/product.md` → "First customer and launch scope").
