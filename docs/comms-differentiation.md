# Comms differentiation — feature research

Research date: 2026-08-27. Companion to `docs/competitive-landscape.md`.

**The question:** what can Commlink do in customer communication that OS Hub
(Ordrestyring's bolt-on) and ClientFlow either cannot do or will not do?

**The answer in one line:** stop competing on inbox quality, and reposition the
inbox as *the firm's evidence-grade record of what was agreed* — legally
durable, owned by the company rather than the employee, and reachable on the
number painted on the van.

Both competitors treat messages as **communication**. Nobody treats them as
**record**. That is the open ground.

---

## Tier 1 — structural, hard to copy, fits Commlink's existing architecture

### 1.1 The `ekstraarbejde` approval trail — SMS as legal evidence
**Status: strongest idea in this document. Nobody in the market does it.**

Danish construction law makes written agreement the pivot of every dispute:

- Under **AB-Forbruger**, changes to agreed work must be agreed **in writing**,
  and "all changes must be approved in writing before execution begins".
- When there is no written documentation, **the contractor carries the burden of
  proof** that extra work was agreed or necessary.
- Case law is explicit that a verbal agreement can survive *if supported by other
  clear evidence, such as an email* — and that contractors "should always follow
  up on verbal agreements with written confirmation".
- Poor documentation plus conflicting statements produces "substantial reductions
  of the contractor's claims".
- Disputes land at **Byggeriets Ankenævn** (for members of Danske Malermestre,
  Dansk Håndværk, Danske Anlægsgartnere m.fl.) or in court.

Every 10–20 person Danish trade firm has lost money to this. It is a known,
named, budgeted pain — not a software preference.

**The feature.** A first-class message type — *Godkendelse* — that is not just
a text:

1. Office or field staff composes a scope + price approval request.
2. Customer receives it as an SMS with a no-login link (see §2.2).
3. Customer approves; the approval is written into the **append-only event log**
   with timestamp, identity, address, message body and the exact scope/price text
   shown at the moment of approval.
4. Any time later, export a **dispute pack**: a PDF of the complete, ordered,
   immutable conversation for that customer or case — every message, every
   approval, every photo, with delivery timestamps.

**Why Commlink specifically.** You already built the hard parts for other
reasons:
- `EventRecorder` + append-only `events` table (X1) is *exactly* an evidence
  ledger. You built it as an audit spine; it is also a legal artefact.
- Message bodies and `channel_data` **deliberately survive customer erasure** —
  already the right call for evidence retention, already documented.
- Upload links (slice 7) already give you tokenless customer-side interaction.
- `external_ref` (X2) lets the pack be scoped to an Ordrestyring sag.

**Why they won't copy it.** ClientFlow's AI "action cards" are internal
suggestions for staff, not customer-facing legal instruments. OS Hub threads per
sag but has no approval primitive and no export. Both would have to build a
retention and immutability story they currently have no reason to build.

**Why it changes the sale.** "Nicer inbox" is a preference. "You will not lose
the next 40.000 kr ekstraarbejde dispute" is a budget line, and the buyer is the
owner, not the office manager.

---

### 1.2 Own the personal-mobile problem — the company keeps the relationship
**Status: the biggest unaddressed problem in the segment.**

In a 15-person VVS firm every svend has the customer's number in their own
phone. The documented consequences:

- **History dies with the employee.** Message history is lost when staff leave —
  "those conversations are gone for good".
- **The customer follows the technician.** "When a technician leaves for a
  competitor, the clients who'd been texting him directly don't know to reach out
  to the business — they just start texting him at his new job."
- **The job record is incomplete.** Schedule changes, approvals and instructions
  agreed by text "never make it back into the official job record" — which
  directly compounds §1.1.
- **No coverage.** Sickness, holiday or departure creates a blind spot nobody
  else on the team can see into.

**The feature.** Every employee sends and receives on the **firm's** number from
the Commlink app. The customer only ever sees one number — the one on the van and
the website. The thread is the company's asset, permanently.

Concretely:
- Per-user identity inside a shared company address (you already separate
  `corporation_addresses` from `identities`, and `is_primary` already governs
  only where *new* exchanges start — every old number stays live for inbound,
  so a customer replying to a retired number still routes).
- Per-user unread (`conversation_reads`) means each person tracks their own
  state without privatising the thread — this is already built and is genuinely
  better-designed than a shared read flag.
- Offboarding is a non-event: revoke the login, keep every conversation.

**Where ClientFlow goes the other way.** Their telephony module gives *each
employee their own number*, with admin control over whether field staff may call
and SMS from the company number. That re-creates exactly the fragmentation this
feature eliminates. Podium proves the opposite model works ("multiple team
members use the same business number from their personal devices").

**Pricing coherence.** This only works if every employee has a seat — which is
precisely the flat per-firm, unlimited-seat pricing recommended in
`competitive-landscape.md` §7.3. ClientFlow's per-user pricing structurally
punishes it. The feature and the price model reinforce each other.

---

### 1.3 Real two-way messaging — and a possible architectural gotcha in competitors
**Status: verify, then weaponise.**

Hard technical fact: **alphanumeric sender IDs cannot receive replies.** A phone
receiving a message from "VVS HANSEN" has no number to reply to, so no two-way
conversation is possible. Two-way requires a long number or short code.

Branded/alphanumeric sender IDs are the **default** in Denmark and the Nordics.
Additionally, Nordic operators run **Sender ID Protection** (DK/NO/SE/FI) that
blocks unregistered or spoofed sender IDs at the network.

Two consequences:

1. **Verify what OS Hub actually sends.** If it uses an alphanumeric sender ID
   for outbound, its "two-way" story is limited or asymmetric. If true, this is a
   30-second demo that ends the comparison. *This needs confirming — it is an
   inference from how Danish SMS defaults work, not a verified claim about OS Hub.*
2. **Register your sender IDs.** Commlink already provisions a real long number
   per firm (`app:attach-address`), which is the correct architecture. But any
   branded outbound must be registered with Nordic operators or it will be
   blocked. Add this to onboarding now, before it bites in production.

---

## Tier 2 — high value, moderate effort

### 2.1 Missed call → automatic text back
The highest-ROI feature in local-business comms, and trades are the archetype
case: the person who could answer is on a roof or under a sink.

Documented benchmarks (US, but the mechanism is universal):
- ~62% of small-business calls go unanswered
- ~85% of callers who reach voicemail never call back
- Each missed call is commonly valued at $100–200 for a service business

**Critical scoping decision: do not build a PBX.** ClientFlow has a full phone
system — IVR, queues, ring strategies, hold music, voicemail, recording, DND.
Competing there is expensive and is not why you win.

Build only the **call → conversation bridge**: forward the firm's number through
Twilio, detect no-answer, and drop an SMS into the customer's existing thread —
"Vi kunne ikke tage telefonen lige nu. Skriv hvad det drejer sig om, så vender vi
tilbage." The reply lands in the inbox as a normal message, attributed to a known
customer with full history.

That captures most of telephony's value for a fraction of the build, and OS Hub
has no telephony at all.

### 2.2 Zero-login customer surface (magic links)
ClientFlow's customer portal requires the customer to **create a password on
first login**. For a 70-year-old customer of a VVS firm that is a dead end.

Documented pattern: online booking portals "create more friction than most
businesses realise — account creation, password fatigue, unfamiliar interfaces".
Magic links are the standard fix, and work over SMS.

You have already built the seed of this: `UploadLinkDialog` (slice 7) — a
tokenised, no-login way for a customer to send photos. Generalise the same
primitive to:

- approve a quote or ekstraarbejde (§1.1)
- pick a time slot from offered windows
- view photos and the treatment/job report
- pay (§2.4)

One expiring link per action, sent by SMS, no account, no password. This is
strictly better UX than ClientFlow's portal and it is an extension of code that
already exists.

### 2.3 Review requests at the right moment — Trustpilot, not Google
Podium's proven engine: automated review request after job completion. Neither
OS Hub nor ClientFlow lists review generation as a feature at all.

Denmark specifics that make this yours to win:
- **Trustpilot is Danish and dominant** — the default review surface here, unlike
  the US where Google dominates
- Trustpilot supports SMS-based review invitations via API, and SMS has far
  higher open rates than Trustpilot's default email flow
- Ordrestyring already partners with **Anmeld Håndværker**, confirming the trade
  review category matters in this market

The inbox knows the job finished *and* has the customer's number and consent
state — it is the correct place to trigger this, and the owner can measure it.

**Compliance caveat — read §3.1 before building this.**

### 2.4 MobilePay payment request inside the thread
MobilePay is the Danish default. **MobilePay betalingslink** (via MyShop) lets a
business send a payment link or QR by SMS or email; the customer taps and pays.
Creating links costs nothing extra beyond normal MyShop transaction pricing.

ClientFlow routes payment through the portal and Stripe; Ordrestyring sells OS
Pay as a separate product. Neither puts "send betalingslink" in the compose bar
of the conversation where the customer already is. Podium's text-to-pay shows
what this does to collection times.

Closing the loop — *agreement → work → approval → payment* — inside one thread is
a coherent story neither competitor tells.

---

## Tier 3 — cheap differentiation from architecture you already have

### 3.1 Consent and compliance as a product feature
Danish **markedsføringsloven §10** requires prior, specific, informed and
unambiguous consent before marketing by SMS. Crucially, the "existing customer
relationship" exception that softens email does **not** apply to SMS the same way.

But **service messages to existing customers do not need consent** — order
confirmations, scheduling, arrival notices — provided they stay service messages.
The moment an offer, discount or sales message is mixed in, it becomes marketing.
Pre-ticked boxes and vague "I accept communication" wording are invalid.

**The feature.** Type every outbound message as *service* or *marketing* in the
model, hold consent state per identity, block marketing sends to
non-consenting identities, and keep the audit trail on the event spine. Surface
it as a simple owner-facing statement: *"Commlink will not let you accidentally
break §10."*

Nobody in this market markets compliance. It is cheap for you — you already have
the append-only log — and it is exactly what the owner and the bookkeeper worry
about. It also protects §2.3 from becoming a liability.

### 3.2 RCS — proof the identity/channel split was right
**RCS Business Messaging is now live in Denmark** (AWS End User Messaging added
Denmark among 22 supported countries; verified, branded senders; automatic
fallback to SMS where unsupported). iOS now supports RCS, so coverage is real.

RCS gives verified brand name and logo, delivery and read receipts, images and
rich cards — over the **same phone-number address space** as SMS.

This is the cleanest possible demonstration that Commlink's core split was
correct: `identities.address_type` is the address *space*, `messages.channel` is
how a message travelled. An RCS message lands in the **existing thread** with the
existing customer. `Channel::addressType()` and `ChannelAdapter::addressType()`
are already the seams.

Competitors need a migration. You need an adapter. Say that out loud in the pitch
— and note that RCS read receipts feed §1.1 (proof the customer *saw* the
approval request).

### 3.3 History follows the address, not the job — make it demoable
Already true in your schema, but currently invisible to a buyer. OS Hub threads
per **sag**; a customer with three jobs over two years has three disconnected
threads, and an inbound SMS from a number not on an open case has no home.

Build the demo deliberately: text the firm's number from a phone attached to no
open case, and watch it land as a named person with full history. Then close the
sag and show the thread survive.

---

## What NOT to build

Scope discipline matters more than feature count for a small team.

| Don't build | Why |
|---|---|
| PBX / IVR / queues / hold music | ClientFlow has a mature one. Expensive, and not why you win. Build only §2.1. |
| Route optimisation, GPS, dispatch | That is Ordrestyring's job. Building it makes you a worse ClientFlow and breaks the "keep your system" promise. |
| Invoicing, payroll, HR, time registration | Same. The layered position is the moat — don't erode it. |
| A Cleo competitor | Two founders shipping a daily-synthesis learning loop. Build the one narrow AI feature instead (see below). |
| WhatsApp, early | Denmark has 94% messenger usage overall, but WhatsApp specifically is weak here — Danish trades run on SMS. Keep the seam (`AddressType`), don't build the adapter yet. |
| A password-protected customer portal | §2.2 is strictly better and cheaper. |

**The one AI feature worth building:** draft a reply to *"Kommer I i dag?"* using
the real scheduled window pulled from the Ordrestyring sag. ClientFlow can only
do this for jobs booked inside ClientFlow. OS Hub does no AI at all. It needs
only read-only sync, which you need anyway.

---

## Suggested build order

Ordered by (differentiation × demo value) ÷ effort:

1. **Mobile inbox + push to the assigned person** — prerequisite for §1.2, and
   already the biggest gap between strategy and product. Before archiving.
2. **Approval / godkendelse message type + event-log capture** (§1.1) — the
   category-defining feature. Ship the capture before the PDF export.
3. **Magic-link customer actions**, generalised from `UploadLinkDialog` (§2.2).
4. **Missed-call → text back** (§2.1) — small Twilio surface, large perceived value.
5. **Dispute-pack PDF export** (§1.1) — the thing that closes the sale.
6. **Consent typing on outbound** (§3.1) — cheap, and gates §2.3 safely.
7. **MobilePay betalingslink in compose** (§2.4).
8. **Trustpilot review request on job completion** (§2.3).
9. **RCS adapter** (§3.2) — when the identity/channel story needs proving.

---

## Positioning, restated

- **OS Hub** = messages attached to cases.
- **ClientFlow** = messages inside an ops platform you must switch to.
- **Commlink** = the company's evidence-grade conversation record — on the firm's
  number, owned by the firm, admissible when it matters, on top of the system you
  already run.

> Ordrestyring styrer sagerne. ClientFlow vil erstatte dem.
> Commlink husker hvad I aftalte.

---

## Verify before relying on

- **What sender ID OS Hub actually uses** (§1.3) — the strongest claim here rests
  on it, and it is currently an inference.
- Whether OS Hub supports assignment, search, or any per-user state.
- Twilio's current Denmark regulatory requirements for provisioning long numbers
  (business documentation is required; confirm lead time before promising
  same-week onboarding).
- Trustpilot API terms for SMS-triggered invitations.
- MobilePay MyShop onboarding requirements per firm — this may be per-customer
  paperwork, which affects whether §2.4 is self-serve.
- Whether review requests to past customers count as service or marketing under
  §10 — get this checked properly before shipping §2.3.
