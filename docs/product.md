# Commlink — Product

A shared email/SMS inbox for Danish trade firms of 10–20 employees, with
invitations (a firm invites many recipients to book a time) as the first
thing it sends in bulk.

**Standalone first** (decided 2026-12-11). Commlink was conceived as a layer
on top of Ordrestyring (order/job management), and that integration is still
planned — but as one optional adapter, not as the foundation. Today the
product runs with no host system, and our own records are the record of
truth.

## Core flow

1. The firm writes to a customer — one message, or an invitation to many
   recipients.
2. The customer replies (or books a time through their personal link).
3. The reply lands in a shared inbox the whole firm works from — not one
   inbox per staff member.

Later, with the Ordrestyring sync: a visit scheduled against a case there
triggers the outbound message.

## Why

Firms coordinate customer SMS/email by hand, across personal phones, with no
shared visibility into who's talked to whom. Ordrestyring, where a firm uses
it, owns scheduling and job management but has no real customer
communication layer. This product owns the communication surface.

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
- **Our `Customer` is the record of truth.** When the Ordrestyring sync
  arrives (an incremental background sync into our own copy of customers,
  cases and planned visits, behind an adapter), it **attaches to existing
  customers** — matching on email or phone and setting `external_ref` —
  rather than creating parallel rows. Ordrestyring wins on name and address
  only for records that carry an `external_ref`.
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
  double-replies or drops it. **The next collaboration feature to build**,
  on its own, without watchers or notifications (decided 2026-12-11):
  - The owner is a `User` (`conversations.owner_id` → `users`), never
    `Staff` — ownership is about who answers, and only users answer.
  - Optional; a conversation starts unowned.
  - The first person to reply to an unowned conversation becomes its owner.
    Only a message typed in the composer does this — an invitation send, a
    confirmation or a channel-less booking line never assigns an owner.
  - Anyone can reassign by hand. Ownership survives archiving, so a
    customer who writes again lands with the same person.
  - Deleting a user leaves their conversations unowned (an event is
    recorded); the deletion is not blocked.
  - The inbox gets a **"Mine"** toggle that narrows whichever tab is open
    (Afventer, Open, Archived) to conversations you own. The tabs stay
    team-wide, and per-user unread is unchanged.
- **Watchers** — who gets notified: automatically if you own the
  conversation or are active on the case, plus anyone added manually.
  Notifications go to watchers, not the whole firm. Parked.
- **Roles** — office/admin can see and write to every conversation; field
  staff can see everything but only reply to customers on their own jobs.
  All conversations are visible to all by default. **Parked until a jobs
  concept exists**: "their own jobs" cannot be checked without cases, so
  everyone stays an admin (D2) until then.

## Notifications

Inbound customer messages get matched to a customer/case and push a
notification to the relevant staff's phones. Field staff work from a mobile
app (view, reply, receive push); office works from a web inbox. Parked: the
first customer works from the web inbox only (see below).

## First customer and launch scope

Decided 2026-12-11. The first customer is a firm that inspects apartments.
**Changed 2026-12-17:** what they need first is **sager, tags and sending
to a group** (`docs/cases-plan.md`), not invitations. Invitationer is built
through slice 7 of `docs/invitations-plan.md` and **shelved** — still a
module, not extended now, likely to return as a layer on a sag. **Email is the lead
channel**; SMS follows once a provider is chosen. Day one is **office staff
only, on the web inbox** — inspectors are bookable `Staff` with no login, so
neither the mobile app nor roles are needed for launch.

**Must ship before launch:**

- Sager, tags and udsendelser from `docs/cases-plan.md` — which of its
  slices make the launch cut is an open question there.
- Email provider: **Mailgun, EU region**, decided separately from SMS — the
  inbound webhook, DNS verification and production SMTP. Each firm's domain
  is added and verified by an **operator command**, like
  `app:attach-address`, not a settings screen. The firm keeps its own
  mailbox: it forwards its address to a Commlink ingest address, and we send
  as that address with DKIM on its domain. An address can send only once a
  test mail has made the round trip intact and the domain is verified
  (`docs/email-plan.md` decisions 3 and 13).
- **Auto-replies**: inbound mail marked automatic (`Auto-Submitted` other
  than `no`, `X-Autoreply`, `Precedence: auto_reply`) lands in the timeline
  but does not move the conversation, put it in Afventer, or count as unread.
- **Bounces**: Mailgun's permanent-failure and rejected events set the
  invitation recipient to Failed with the reason shown, and add a line to
  the conversation.
- **Spam**: the inbound webhook drops what Mailgun flags as spam before
  ingest; everything else goes through.
- The production deploy (see below), with a **queue worker** — the `prod`
  profile has none today, so production would accept every send and deliver
  nothing.
- **Error tracking hosted in the EU** (Sentry EU or Flare), plus the
  stalled-message check.
- A **data processing agreement** with each firm. The firm is the data
  controller, with its own legal basis for contacting its recipients;
  Commlink is its processor. No consent capture is built into the product.

**After launch:** the rest of `docs/cases-plan.md`, ownership, Reverb in
production. Invitations slice 8 (SMS) waits with the rest of invitations.

## Production deploy

Decided 2026-12-11; the hosting provider is not.

- **Everything stays in the EU** — app server, database, object storage,
  email provider. A hard constraint on every choice below.
- **Plain Docker Compose** on an EU VPS, no Dokploy. Compose runs the app
  containers (PHP, nginx, queue worker, scheduler, later Reverb); **Postgres
  and S3 storage are bought as managed EU services**, not run in Compose.
  Preferably one provider for compute, database and storage (one bill, one
  data processing agreement, one region) — which one is open.
- A **Caddy** container is the only public entry: automatic Let's Encrypt
  certificates, routing by subdomain to the internal `api` and `web` nginx.
  It replaces the `dokploy-network` external network.
- **CI builds, the server only pulls.** A GitHub Actions workflow builds the
  prod images, pushes them to GHCR, then over SSH runs `compose pull &&
  compose up -d`. Rollback is re-pulling the previous tag.
- **Migrations are their own deploy step** —
  `compose run --rm app php artisan migrate --force` before the new
  containers start, never in an entrypoint (it would run once per
  container).
- The worker stops gracefully (`stop_grace_period` long enough for a send
  to finish) and the deploy runs `php artisan queue:restart`, so no job is
  killed mid-delivery.
- A few seconds of downtime per deploy is accepted; deploy outside working
  hours. Mailgun retries a webhook that hits the gap.
- Secrets live in a root-owned, mode-600 `.env` on the server; GitHub holds
  only the SSH deploy key.
- The first customer launches on the 30-second poll only; Reverb in
  production is a follow-up.

## Parked, deliberately not decided now

- The hosting provider (Scaleway or UpCloud are candidates).
- The SMS provider (inMobile leads, `docs/provider-analysis.md`).
- Invitations' channel when a recipient has both phone and email (slice 8).
- Reverb in production.
- Watchers and notifications.
- The mobile inbox and push (`docs/mobile-plan.md`).
- The Ordrestyring sync.
- Roles.
- Data retention — messages, photos and bookings are kept until a customer
  is erased. Automatic retention is a later per-firm setting; the firm, as
  controller, sets the period.
- Newsletter filtering in the inbox.
- Keeping the firm's existing phone number, and voice.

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
Mailpit in development (`docs/email-plan.md`). Mailgun is wired in — the
inbound webhook, sending over its API, proving each address in both
directions, and the delivery-event webhook for bounces — but not yet tried
against a real account. Auto-replies and bounces are handled as the launch
list below says.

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
