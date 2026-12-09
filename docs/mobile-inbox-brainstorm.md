# Mobile inbox — brainstorm

Working doc. Not a spec yet — capturing options and open questions before we
commit to a slice plan. `app/` is currently a shell only (login + one
placeholder screen, see `CLAUDE.md`); nothing here is being built until we
turn it into an actual plan.

## What we know going in (from `docs/product.md` / `docs/inbox-plan.md`)

- Field staff work the mobile app; office works the web inbox. Both hit the
  same API.
- Role split: office/admin see and write to every conversation. Field staff
  see everything but can only **reply** to customers on their own jobs.
  (Case/job linkage isn't built yet, so this can't be enforced today —
  worth flagging as a dependency.)
- Watchers/notifications were built once on the web side and then **removed
  deliberately**, pending a decision on how notification should behave. Push
  on mobile presumably waits on the same decision.
- Conversations group by person (customer), not by channel — a phone
  number is one address across SMS/WhatsApp/voicemail/etc.
- Core model: conversations → threads → messages, channel-agnostic. The web
  inbox already has queue, merged timeline, reply, compose, and "name an
  unknown number."

## Questions to brainstorm

### Scope of a first mobile slice
- Read-only inbox (list + conversation view) before reply? Or reply from
  day one?
- Does a field-staff-only reply restriction ship in v1, or does v1 allow
  replying to anything (mirroring "no roles yet" from the tenancy model)
  until case-linkage exists to enforce it properly?

### Navigation / IA
- Single conversation list (like web's queue) or split by
  assigned-to-me vs. everything?
- Conversation detail: same merged-timeline concept as web, adapted to a
  single-column mobile layout?

### Compose / reply
- Reuse the same "compose to a number or a customer" flow, or trim it for
  a phone-sized target (reply-only, no cold compose, initially)?
- Photo attachments — relevant given the product doc's "upload links for
  photos" work in slice 7 on web. Does mobile send/receive photos on day
  one, given it's a camera-equipped client?

### Real-time / freshness
- Web pushes over Reverb (WebSocket) with a poll fallback,
  dev-only for now. Does mobile get the same, or start on plain polling
  until Reverb is wired for prod?

### Push notifications
- Explicitly deferred pending the watchers/notifications decision. Worth
  listing what that decision needs to answer before mobile push is
  buildable: who gets notified (owner? watcher? whole firm?), and on what
  event (`message.received` only, or also assignment changes?).

### Offline / connectivity
- Field staff are presumably on-site with patchy signal. Does v1 assume
  always-online (simplest), or do we need any local caching / retry-on-send
  from the start?

### Auth / session
- Already solid: bearer token in Keychain, `AuthContext` mirrors web's
  contract. No open question here, just noting it's the floor to build on.

## Non-goals (for now, per `CLAUDE.md` scope rules)

- Push notifications (blocked on the watchers/notifications product
  decision).
- `app/` Dockerfile, Compose service, or a native E2E runner.
- Enforcing the field-staff reply restriction (blocked on case/job
  linkage, which doesn't exist yet).

## Open questions to resolve before writing a slice plan

1. What's the minimum useful mobile release — read-only, or read+reply?
2. Do we tackle the watchers/notifications decision first (it blocks push),
   or ship a pollable, no-push mobile inbox as an interim step?
3. Photos on mobile compose: v1 or later slice?
