# Information Architecture: Commlink web — inbox, cases and tags

Structural plan for adding **sager** (cases), **tags**, **projekter** (as tag
groups), **visninger** (saved inbox views) and **udsendelser** (group sends)
to the existing web app. Extends what is built (`web/src/App.tsx`,
`components/app-sidebar.tsx`, `pages/inbox/index.tsx`); nothing here replaces
it.

Brainstormed and decided 2026-12-17. No design brief exists; the decisions
below come from that conversation. Market research behind the choices
(Front, Help Scout, Missive, Linear, Zendesk, Jobber, ServiceTitan, OS Hub)
is summarised at the end.

## Decisions this rests on

1. **Sag** is a real entity: one customer, title, case number, address,
   status open/closed, `externalRef()` (X2). No fixed phases. Never required —
   customer, conversation and message work as today without one.
2. **Projekt** is a named group of tags with a lifecycle: open / archived.
   Nothing more (no dates, owner or progress). Archiving a project hides its
   tags from autocomplete and filters; history keeps them. This is the main
   defence against tag sprawl.
3. **Tags** are one shared pool per corporation. A tag belongs to a project
   or stands alone. Tags go on **customers and sager** only — not on
   conversations or messages for now (a polymorphic pivot keeps that a
   switch, not a remodel). Tags carry no built-in behaviour.
4. **The sag link sits on the message** (`case_file_id`, nullable), set when
   sending from a sag. A reply to an email inherits the sag of the message it
   answers (`In-Reply-To`). Inbound SMS is not guessed yet.
5. **Conversations stay one per customer.** A send never creates a second
   conversation; a group send always starts a **new email thread** per
   recipient (own subject, no `In-Reply-To`). SMS has one thread per number.
6. **A send does not move a conversation** — not up the list, not into
   Afventer, not out of the archive. Only the customer's reply does.
7. **Group send by tag:** the sender picks *customers* or *sager*; tags are
   never inherited between them. Sager → one message per sag, so a customer
   with two matching sager gets two. The recipient list is frozen and shown
   before sending, with a warning ("3 kunder får 2 beskeder") and rows that
   can be removed.
8. **Udsendelse** is stored as its own entity (what, who sent it, which tag,
   recipients → each message), so "who got it / who replied / who failed"
   can be answered.
9. **Visninger** are saved filter combinations, **shared by the whole firm**,
   listed under Indbakke in the sidebar. Afventer, Åben and Arkiveret become
   built-in views.
10. **Everyone is admin for now (D2)**: anyone can create, rename, merge and
    delete tags, projects and views.
11. **Invitationer** stays a module behind `Module::Invitations`, shelved;
    likely revisited later as a layer on a sag.

## Site Map

Existing routes unchanged unless marked **new** or **changed**.

- Indbakke `/inbox` (landing page; `/` redirects here)
  - Afventer `/inbox` (default view, bare URL)
  - Åben `/inbox?view=open`
  - Arkiveret `/inbox?view=archived`
  - Firm view **new** `/inbox?view=v{id}`
  - Udsendelser **new** `/inbox/broadcasts`
    - Udsendelse **new** `/inbox/broadcasts/:id`
    - Ny udsendelse **new** `/inbox/broadcasts/new`
  - Samtale `/inbox/:id` (keeps `?view=`)
  - Ny samtale `/inbox/new`
- Sager **new** `/cases`
  - Sag **new** `/cases/:id`
  - Ny sag **new** `/cases/new` (or a dialog from customer / conversation)
- Kunder `/customers`
  - Kunde `/customers/:id` (**changed**: tags, sager)
- Invitationer `/invitations` (module, shelved)
- Medarbejdere `/staff`
- Virksomhed `/corporation`
  - Tags og projekter **new** `/corporation/tags`
- Indstillinger `/settings/*`
- Public, no login: `/u/:token`, `/b/:token`

## Navigation Model

- **Primary (sidebar, level 1):** Indbakke, Sager **new**, Kunder,
  (Invitationer when the module is on), Medarbejdere, Virksomhed. Six at
  most.
- **Secondary (sidebar, level 2) — under Indbakke only:** built-in views
  (Afventer, Åben, Arkiveret) with counts, a divider, the firm's own views
  with counts, then Udsendelser. "+ Ny visning" at the end. From ~10 firm
  views, the rest fold behind "Vis flere".
- **In-content navigation:** a filter bar above the conversation list (tag,
  kanal, sag / ingen sag, search) — a filter combination can be saved as a
  view. Chips (sag, tag) are links everywhere they appear.
- **Collapsed sidebar (icons):** Indbakke opens a small menu of its views on
  click/hover rather than losing them.
- **Utility:** user menu (settings, logout) as today.
- **Mobile web:** the list/conversation swap as today; views reachable from
  the sidebar sheet. The native app (`app/`) is out of scope here — field
  staff will likely enter through "mine sager i dag", not the inbox.

Max depth: two levels in the sidebar, one more click into a record.

## Content Hierarchy

### Indbakke with a conversation open (`/inbox/:id`) — where 80 % of time goes

List row:
1. Name + unread count — decides who to answer first
2. Last message snippet
3. Chips: sag and tags, at most 2 then "+N", so rows don't grow
4. Channel icon, time

Conversation pane:
1. Timeline + composer — where the work happens
2. "Vedrørende sag …" chip in the composer when replying about a sag
3. **Collapsible customer box** above the timeline: the customer's tags and
   open sager as clickable chips; tags can be set here. Collapsed by default
   to a single line once the conversation has messages.
4. Per message: sag chip; "Del af udsendelse: …" when it came from one

### Sag (`/cases/:id`)
1. Title, case number, address, status — what this is
2. Messages linked to this sag, across channels, newest first, each opening
   its place in the conversation — what was said
3. Customer (link) and tags
4. "Send besked" from the sag (sets the sag link and placeholders)

### Sager (`/cases`)
1. Open sager, newest activity first
2. Filters: tag (incl. by project), customer, status
3. Closed sager behind the status filter

### Kunde (`/customers/:id`) — changed
1. Name, addresses (identities), tags
2. Sager (open first)
3. Conversation link (existing)

### Udsendelser (`/inbox/broadcasts`, `/inbox/broadcasts/:id`)
- List: one line per broadcast — subject, date, sender, "80 modtagere ·
  12 svar · 2 fejlet". Newest first.
- Detail: recipients with status (sendt / svaret / fejlet), filterable by
  status; a row opens that person's conversation.

### Tags og projekter (`/corporation/tags`)
1. Open projects, each with its tags and usage counts
2. Standalone tags
3. Archived projects (collapsed)
4. Actions: rename, merge, delete, archive project

## User Flows

### Answer what is waiting
1. User lands on `/inbox` (Afventer)
2. Opens the top conversation
3. Replies
   - If the customer has exactly one open sag → composer suggests it
   - If several → composer asks which (or none)
4. Conversation leaves Afventer

### Find a customer or conversation
1. Types in the list search (server-side: name, number, email, case number,
   message text)
2. Opens the match → `/inbox/:id` or `/customers/:id`

### Create a sag and write from it
1. From a customer, the customer box, or `/cases` → "Ny sag"
2. Fills title, address (prefilled from customer), optional case number, tags
3. Lands on `/cases/:id` → "Send besked"
4. Message goes into the customer's conversation with the sag link

### Group send
1. `/inbox/broadcasts/new` (or "Send til gruppe" from a filtered customer or
   sag list)
2. Picks a tag, then **Kunder** or **Sager**
   - If the chosen side has no matches but the other does → "14 sager har
     tagget. Send til sagerne i stedet?"
3. Writes subject + body with placeholders
4. Reviews the frozen recipient list
   - If a customer gets more than one → warning, rows removable
5. Sends → lands on the broadcast's detail page
6. Replies land in each person's conversation and surface in the inbox

### Tag a customer
1. In the customer box, list row (bulk), or customer page → "+ tag"
2. Autocomplete shows existing tags grouped by project
   - If no match → "Opret 'X'" with a project picker (or standalone)

### Save a view
1. Sets filters in the list filter bar
2. "Gem som visning" → name
3. View appears under Indbakke for the whole firm

### Close out a project
1. `/corporation/tags` → project → "Arkivér"
2. Its tags disappear from autocomplete and filters; existing records keep
   them in history

## Naming Conventions

| Concept | Label in UI | Code | Notes |
|---|---|---|---|
| Case | Sag / Sager | `CaseFile` | Never "opgave" or "job" in the UI |
| Tag group with lifecycle | Projekt | `Project` | Only open/archived; don't promise more |
| Label | Tag | `Tag` | Not "etiket" or "mærke" |
| Chip showing a tag or sag | — | `TagChip`, `CaseChip` | Visual only, no UI word |
| Saved filter | Visning | `InboxView` | Not "mappe": a conversation is never "in" one |
| Group send | Udsendelse | `Broadcast` | Not "kampagne" — signals marketing |
| Built-in views | Afventer / Åben / Arkiveret | existing | Unchanged |

**Sag is `CaseFile` in code** (decided 2026-12-17): `Case` is a reserved
word in PHP and cannot be a class name, and `Job` collides with Laravel's
queue jobs. Table `case_files`, foreign key `case_file_id`, following the
class — the UI still says "Sag".

## Component Reuse Map

| Component | Used on | Behaviour differences |
|---|---|---|
| `TagChip` / `CaseChip` | List rows, customer box, customer, sag, sager list | Removable where editable; link everywhere |
| `TagPicker` (autocomplete, grouped by project, inline create) | Customer box, customer, sag, list bulk action, filter bar | Create allowed except in the filter bar |
| `FilterBar` | Inbox list, sager list, customers list | Only the inbox offers "Gem som visning" |
| `RecipientPreview` | New broadcast (later: invitations) | — |
| `CustomerBox` (collapsible) | Conversation pane | — |
| Sidebar sub-items | Indbakke | First sub-menu in the sidebar; built generic |

## Content Growth Plan

| Content | Grows | How the IA copes |
|---|---|---|
| Conversations | Fast | Pagination/infinite scroll, server-side search, archive as a view |
| Sager | Steadily | Open by default; closed behind a filter |
| Customers | Steadily | Tag filter and bulk tagging |
| Udsendelser | Slowly | Plain list, newest first |
| Firm views | A little (3–10) | Sidebar; "Vis flere" past ~10 |
| Tags | Prone to sprawl | Projects archive their tags; autocomplete before create; merge/rename |

## URL Strategy

- Pattern: `/section` for lists, `/section/:id` for records, English slugs as
  today (`/inbox`, `/customers`, `/cases`).
- Dynamic segments: numeric ids. Static siblings (`/inbox/new`,
  `/inbox/broadcasts`) rank above `/inbox/:id` in React Router.
- Query parameters:
  - `view` — `open`, `archived`, or `v{id}` for a firm view; absent means
    Afventer (as today). Kept when opening a conversation.
  - Filters on lists: `tag` (repeatable), `channel`, `case=has|none`,
    `status`, `q`. A firm view is a stored set of these.

## Out of scope here

Tags on conversations/messages, guessing the sag for inbound SMS, personal
views, "Mine" (comes with ownership), rule-based auto-tagging, tag groups
with single choice, field staff entry in `app/`, invitations on a sag.

## Research behind the choices

- Tag sprawl and inconsistency are the most reported pain (Front community:
  300–400 tags after a migration; Help Scout advises agreeing tags as a
  team) → projects that archive their tags, autocomplete before create.
- Bulk tagging by hand is a reported pain (Jobber community) → tag from list
  bulk actions.
- Case-as-thread fragments history (OS Hub) → sag on the message, one
  conversation per customer.
- Folders/multiple inboxes lock a conversation in one place → views, not
  folders.
- Opaque automatic sorting erodes trust (Gmail categories) → no automatic
  sorting; later only visible rules that set tags.
- Front Links show a linked object as a chip with "view all conversations" →
  the sag chip and the sag page.
