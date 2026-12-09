# Commlink — Product

A shared SMS/email inbox for trade firms, layered on top of Ordrestyring
(order/job management software used by Danish trade firms of 10–20
employees) — **not** a replacement for it.

## Core flow

1. A visit gets scheduled against a case in Ordrestyring.
2. That triggers an outbound notification (SMS first, email later) to the
   customer.
3. The customer replies.
4. The reply lands in a shared inbox the whole firm works from — not one
   inbox per staff member.

## Why

Ordrestyring owns scheduling and job management, but has no real customer
communication layer. Firms currently coordinate customer SMS/email by hand,
across personal phones, with no shared visibility into who's talked to whom.
This product owns the communication surface only; Ordrestyring stays the
system of record for customers, cases, and visits.

## Data model

- **Conversations** are grouped at the **customer** level, with an optional
  link to a specific case — a conversation doesn't require a case.
- **Channel matching**: an address resolves to a customer, whatever kind of
  address it is — SMS by phone number, email by the address the customer
  writes from. Both are `identities`, one store, so an address written on a
  customer's record is immediately one the inbox can answer on.
- **The firm's own addresses are per-corporation, not per-case.** A firm owns
  one or more numbers and mailboxes on its own DNS-authenticated domain, with
  one primary per kind deciding where *new* exchanges start. The per-case
  address idea this document used to describe is deferred until the
  Ordrestyring sync exists — there are no cases to address yet. See
  `docs/email-plan.md` for the decision and its consequences.
- The app keeps its own synced copy of Ordrestyring's customers, cases, and
  planned visits (read via an incremental background sync), so channels can
  plug in via an adapter without the core conversation model depending on
  Ordrestyring's shape directly.
- **A timezone on `Corporation` is deferred, and probably never needed.**
  Every timestamp is stored UTC and formatted client-side from the
  browser's own zone, and the browser is always sitting in the firm's
  zone, so a stored zone would be redundant today. It starts to matter
  the moment the server renders a time into text with no browser present:
  a visit reminder whose body says "tirsdag kl. 9", quiet hours ("no SMS
  before 08:00"), or anything bucketed by day — grouping in UTC cuts the
  Danish day at 01:00/02:00. None of those need a *per-corporation* zone
  though; they need *a* zone, which for Danish trade firms is one config
  value. Add that config default first, keep storing UTC with an explicit
  `->setTimezone(...)` at format time, and promote it to a
  `corporations.timezone` column only once two tenants genuinely sit in
  different zones.

## Collaboration model

Three separate concepts, deliberately not conflated:

- **Ownership** — one responsible person per conversation, so nobody
  double-replies or drops it.
- **Watchers** — who gets notified: automatically if you own the
  conversation or are active on the case, plus anyone added manually.
  Notifications go to watchers, not the whole firm.
- **Roles** — office/admin can see and write to every conversation; field
  staff can see everything but only reply to customers on their own jobs.
  All conversations are visible to all by default.

## Notifications

Inbound customer messages get matched to a customer/case and push a
notification to the relevant staff's phones. Field staff work from a mobile
app (view, reply, receive push); office works from a web inbox.

## MVP scope

Ordrestyring sync + a dedicated SMS number per firm + visit notifications +
inbound replies into a shared inbox (assignment, watchers, roles) + a mobile
app with push + a web inbox.

**Later, deliberately not now**: email channel, keeping the firm's existing
phone number, voice, further Ordrestyring-adjacent integrations.

## Deferred infrastructure

**Redis is deferred, and must stay a config change rather than a migration.**

Everything runs on Postgres today — `CACHE_STORE`, `SESSION_DRIVER` and
`QUEUE_CONNECTION` are all `database`, and there is no Redis anywhere in
`docker-compose.yml`. That is a choice, not an oversight: one datastore is
one thing to operate and one way to be down, which matters for a team with
no on-call rotation.

The performance case for adding it is close to nonexistent at this size. The
inbox polls every 30 seconds as its WebSocket fallback, so fifty concurrent
users is under two requests a second — Postgres does not notice that.
Moving sessions, cache and the rate limiter to Redis would save low
single-digit milliseconds on a request already taking fifty or more. The
real latency in this product is Twilio and SMTP round trips, and queued
delivery removes those from the request entirely
(`docs/email-attachments-plan.md` slice 5) — which works identically on the
database driver.

**Two things would actually trigger adopting it, and neither is speed:**

- **Queue observability.** Laravel Horizon works only on Redis queues.
  Without it, a growing backlog or a merely slow worker is invisible — the
  stalled-message rule in slice 5 catches a *dead* worker and nothing
  subtler.
- **Reverb on more than one instance.** Multiple Reverb instances need a
  Redis pub/sub backplane, or a client connected to one never receives an
  event published from another. Reverb is dev-only today; this becomes
  mandatory the day production scales past a single instance.

**The likely shape if it lands**: Redis for cache and the Reverb backplane,
Postgres keeping the queue. Cache lost to a restart costs nothing; a lost
queued job is a message a firm believes it sent. The only thing that split
gives up is Horizon, which is Redis-queue-only — so wanting Horizon badly
enough is the one argument for putting the queue there too, and it comes
with verifying persistence rather than assuming it.

**What must stay true so this remains a config change:**

- Reach the queue, cache, session store and rate limiter only through
  Laravel's own facades and contracts. Nothing may query the `jobs` or
  `cache` tables directly, or join against them — that is precisely what
  would turn a driver swap into a rewrite.
- Nothing may put anything in the cache it cannot afford to lose. The
  database cache store survives a restart and Redis without persistence does
  not, so code that quietly depends on cache durability would break only in
  production, months later, and for reasons nobody would connect to this
  decision.
- The two Redis connections already defined in `config/database.php`
  (`default` on DB 0, `cache` on DB 1) stay as they are. That split exists
  so `cache:clear` cannot flush queued jobs, and it is already wired even
  though nothing uses it.

## Current build state

The repo has been restructured for this product (`server/` Laravel API +
Sanctum, `web/` React SPA) on top of the tenancy foundation — Staff and
Customer. The inbox core model has landed: conversations, identities,
threads and messages, with the link/merge/unlink mechanics and phone
normalization (slice 1 of `docs/inbox-plan.md`).

The channel adapter interface and a provider-neutral SMS adapter have landed
too (slice 2). So has the inbox API (slice 3), and the web inbox itself
(slice 4) — the queue, a conversation's merged timeline, replying, composing
to a number or a customer, and putting a name to an unknown number. The
inbox has replaced the dashboard as the landing page. Archiving has landed
(slice 6): Afventer / Open / Archived tabs, where Afventer is the queue of
conversations still awaiting a reply from the firm, oldest first, and an
archived conversation reopens when the customer writes again. Staff can
leave internal notes on a conversation, and customers can be given email
addresses alongside their phone numbers.

**No SMS provider is wired up.** Twilio was removed and its successor is not
chosen (`docs/provider-analysis.md`), so `log` is the only SMS transport and
inbound texts can only be simulated. **The product works end to end in
development**: a simulated text arrives, the firm sees it, and somebody
answers.

The email channel is built up to the provider: corporation addresses,
modules, threading, sanitizing and a rich composer, with outbound landing in
Mailpit in development (`docs/email-plan.md`). The real inbound webhook, DNS
verification and production SMTP wait on the same provider decision.

Conversations group by **person**, and a person is reached at addresses: a
phone number is one address whether the customer texts it, sends a picture
to it, messages it on WhatsApp or leaves a voicemail, so those channels will
join the same exchange when they arrive rather than splitting the person up.
An unknown number becomes a customer nobody has named yet — shown in the
inbox by their number, kept out of the customer list until somebody says who
they are.

Watchers and notifications were built and then removed again — deferred
until the team is ready to decide how notification should behave.

The mobile app (`app/`, Expo + React Native) exists as a shell: a field-staff
login on a phone reaches the API and comes back authenticated, holding a
bearer token in the device keychain, covered by Maestro E2E flows on the iOS
Simulator. It has no inbox screens and no push yet — `docs/mobile-plan.md`
is the plan for them.

Still to come: a real SMS and email provider, attachments on email
(`docs/email-attachments-plan.md`), the mobile inbox, and
watchers/notifications. No Ordrestyring sync yet. See `CLAUDE.md` for the architecture and what's
actually built versus planned.
