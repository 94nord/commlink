# Competitive landscape

Research date: 2026-08-27. Sources are public web pages plus vendor help docs
(ClientFlow's `/help/docs/*` is effectively their in-app manual). Nothing here
came from behind a login — see "Gaps in this research" at the bottom.

This document exists to answer one question: **where does Commlink actually
stand, given that both flanks of its intended position are now occupied?**

---

## 1. The headline finding

Commlink's thesis — *a shared inbox where conversations group per customer, not
per channel and not per job* — is no longer unclaimed.

- **Ordrestyring already ships a comms bolt-on** (OS Hub). It is case-scoped,
  which is the thing Commlink's architecture explicitly rejects. It is weak, but
  it exists, it is cheap, and it is sold by the vendor the customer already pays.
- **ClientFlow has published Commlink's exact architectural argument as a
  marketing blog post** — "En tråd per kunde, ikke per kanal" — and shipped it.

The position that remains genuinely empty is narrow but real:
**a customer-scoped shared inbox that does not require leaving Ordrestyring.**
ClientFlow requires rip-and-replace. OS Hub requires accepting case-scoped
threading. Nobody occupies the middle.

---

## 2. Ordrestyring.dk — the incumbent Commlink layers on

| Fact | Detail |
|---|---|
| Legal entity | Aceve Danmark ApS (formerly Ordrestyring ApS), CVR 33859724, København |
| Ownership | Part of Swedish **HVD Group** since 2018 |
| Headcount | ~79 employees |
| Scale | "Over 30.000 brugere" / 30,000+ håndværkere; describes itself as Denmark's largest sagsstyringssystem |
| Growth | Reported ~20% growth, "rekordresultat" press coverage |

### Pricing
- **Standard**: 339 kr/user/month, **12-month binding**
  - Volume: 1–10 → 339 · 11–20 → 305 · 21–30 → 288 · 31–40 → 271 · 40+ → 237
- **Flexible**: 549 kr/user/month, 30-day binding
- Add-ons: OS Vehicle (GPS), OS Pay, OS Hub, KlarPris Light, report module
- 14-day free trial

### OS Hub — the direct competitor to Commlink
This is the single most important competitive fact in this document.

- "Skriv sms og mails med jeres kunder direkte i jeres Ordrestyring"
- Channels: **SMS, email, billeder og dokumenter**
- **Pricing: 495 kr/month flat, regardless of licence count** + 0,79 kr per SMS
  unit (160 chars). Emails sent "uden meromkostninger". 14-day trial.
- "Alle beskeder er samlet ét sted", visible to selected employees
- "Hver medarbejder på sagen får selv en påmindelse, når kunden svarer tilbage"
- Works from PC and mobile
- Automatic customer reminders ahead of jobs

**The architectural weakness — and Commlink's wedge:**
> "alle beskeder knyttes til de enkelte **sager**"

OS Hub threads messages **per case (sag)**, not per customer. A customer with
three jobs across two years has three disconnected threads. An inbound SMS from
a number that isn't currently on an open case has no obvious home. This is
precisely the failure mode Commlink's data model was designed around
(one live conversation per customer, enforced by partial unique index; identity
= address, not transport; history follows the address).

### Integration surface (critical, and unresolved)
- Integration partners across payroll (Proløn, Zenegy, EG, Dataløn, Danløn),
  accounting (e-conomic, Billy, Dinero, Uniconta, Dynamics NAV/C5), GPS
  (Keatech, Webfleet, ABAX, Fleetcomplete, TrackMe, Nanolink), plus Ziik,
  KlarPris, Rackbeat, Jublo, Relatel and ~15 others
- Site states integration with other systems **is possible via the API**
- A partner programme exists at `ordrestyring.dk/bliv-partner/` — revenue
  streams listed include system sales, add-on products, onboarding, support
  hours and training. **No public API docs, no published terms, no rate limits.**
- Plecto's integration docs state Ordrestyring **does not support webhooks**
- An API explorer appears to exist at `beta7-api.ordrestyring.dk`

**Implication:** the Ordrestyring sync will almost certainly be **polling-based**,
which matches what `CLAUDE.md` already assumes ("incremental background sync into
our own copy"). But partner API access is unconfirmed and gates the whole
strategy. This is the highest-priority unknown.

---

## 3. ClientFlow (clientflow.nu) — the direct product competitor

A modern all-in-one **replacement** for Ordrestyring, aimed at Danish service
companies with 1–50+ employees and recurring visits.

### Company
- Founders: **Daniel Høyrup** (branding/marketing/sales) and **Thomas Sparegodt**
  (development). Team is "just the two founders plus a small circle".
- Target: window cleaners, cleaning firms, VVS, electricians, HVAC, landscapers,
  pest control — service firms with physical customer locations and recurring work
- Stated values: mobile-first, speed over complexity, Danish localisation,
  no long contracts, "no hidden surprises"

### Pricing (ekskl. moms, 14-day trial, ingen binding)
| Tier | Base | Per user | Fits |
|---|---|---|---|
| Starter | 199 kr/md | +99 kr | 1 user |
| Professional | 699 kr/md | +129 kr | 1–3 users ("most popular") |
| Enterprise | 1.199 kr/md | +229 kr | 3–50+ |

Early-adopter intro pricing (3 months) roughly halves all of the above.

Variable: **SMS 0,35 kr/besked** · phone number 399 kr/md · GPS tracker
99 kr/md (Enterprise) · AI credit packs 99–499 kr/md (1.000–5.000 credits).
(Note: their Cleo module page claims AI is included with no separate licence —
the pricing page lists credit packs. Inconsistent; worth watching.)

### The communication module — near-identical to Commlink's scope
- Channels: **calls, SMS, email, WhatsApp Business** (Enterprise).
  Facebook Messenger "på roadmap'et".
- "Opkald, SMS og email vises i samme samtale — som en tråd i Messenger"
- **Multiple inboxes** (primary, sales, support, claims), each with its own
  email address and icon; per-user access restrictions; personal view
- **Statuses: Åben / Lukket / Udsat** (snooze with "I morgen kl. 09:00",
  "Om 3 dage")
- **Internal notes**, visually distinct, invisible to customers
- **Templates** with variables `{contact_name}`, `{company_name}`,
  `{order_date}`, `{address}`, across categories (general, offers, scheduling,
  follow-up, payment, custom)
- **Real-time presence**: colleague avatars on the thread, live "skriver…"
  indicators to prevent duplicate replies
- Unread badges per inbox, live re-sorting, push updates
- Email: subject, To/CC/BCC, rich text, attachments, selectable signatures
  (optionally admin-approved), DKIM/SPF domain verification
- SMS: character/part counter, routed via their own telephony platform
- Bounce handling with address-verification prompts

### Their stated data model (from the blog post)
> "en samtale hører til én kunde og én indbakke — ikke én kanal"
> "aldrig to åbne samtaler for den samme kunde i den samme indbakke"

Single routing key `conversation_id`. Conversation is the atomic unit, not the
channel. Calls carry metadata (duration, respondent, status). When a customer
changes number or email, staff are prompted to confirm identity rather than the
system silently creating a duplicate.

**This is, essentially, Commlink's model.** Compare Commlink's partial unique
index enforcing one live conversation per customer.

### Telephony (full PBX — well beyond Commlink's scope)
Click-to-call, dialer, auto-contact-creation for unknown callers, IVR
("tryk 1 for…") with queue routing, keypad selections that trigger SMS,
ring-all/round-robin/random distribution, hold music, per-weekday business hours
and after-hours handling, voicemail with badges and playback, call recording,
personal numbers per employee, Do Not Disturb, admin control over whether field
staff may call/SMS from the company number.

### AI — "Cleo"
- Reads inbound mail and **creates leads automatically**
- Drafts email and quote replies; summarises long threads and calls
- Transcribes and summarises every call (Whisper-based pipeline, encrypted,
  **stored in EU**), bullet summaries plus a customer-mood assessment
- Action cards for booking changes, cancellations, subscription updates,
  contact edits, complaint logging — all editable before execution
- Hard constraint: "AI'en sender aldrig automatisk svar til kunder"
- **A genuine learning loop**: daily synthesis at 03:00 UTC of outgoing messages
  into three-tier templates (Seed < Learned < Manual); business rules extracted
  from thumbs-up/down feedback, awaiting approval, max 15 active rules;
  a "The Pulse" adoption dashboard under Settings → AI Learning

### Other modules
Leads (Kanban) · Ruteplanlægning (AI route optimisation) · Dagsprogram ·
Flåde/GPS · Rapporter · Kundekartotek · Workflow automation · Fakturering ·
Abonnementer · Team feed/chat · HR module (sick leave, vacation, complaints)

### Customer portal (included in **all** plans)
Web, no app install. Password on first login. Shows upcoming visits 6–12 months
ahead plus full service history, all invoices with payment status, treatment
reports. Customers can **reschedule or cancel within admin-set rules** (e.g.
min. 48h notice). Messaging tied to a specific booking or invoice rather than a
separate SMS thread. Per-customer/per-group visibility rules. Multi-property
support with one login. MobilePay payment.

### Contact data model
Unified contact record with an "Er virksomhed" toggle (reveals CVR + contact
person). Multiple addresses per contact, validated and geocoded via **DAWA**,
with per-address notes. Phone standardised to +45. Duplicate warnings on
matching name/email/phone, with selective merge — "alle opgaver, abonnementer og
kommunikationshistorik samles under én kontakt". Third-party billing ("En anden
kontakt betaler") for e.g. property administrators.

### Mobile app
iOS 15+ / Android 7+, shared core, simultaneous releases. Day plan with Flow and
overview tabs; task states Planned → Drive → Complete; "Kør" starts GPS
navigation and stamps departure time; completion form with service notes,
address notes, office messages, photos, auto GPS capture; call/SMS from the task
card; quick lead creation from the field; problem reporting; invoicing with
payment links from the job. **Offline banner with cached data and sync on
reconnect; also installable as a PWA.** Push for new assignments, schedule
changes, and office messages.

### Integrations
Dinero, e-conomic, Billy (coming), MobilePay, Stripe, Skråfoto (aerial photos
for pricing), Meta (Facebook/Instagram lead ads). Payroll export to Danløn and
e-conomic. **No public API, webhooks or Zapier disclosed. No integration with
Ordrestyring or Minuba — they are targets, not partners.**

### Go-to-market — aggressive and worth studying
- Dedicated `/vs/<competitor>` **and** `/alternative/<competitor>` pages for
  Fenster, Previsto, SkvizBiz, FieldService.dk, Minuba, **Ordrestyring**,
  Cleanmanager, Workmaker — plus Planday, Tamigo, Relesys, EasyCruit
- Competitor "anmeldelse — fordele, ulemper og alternativer" blog posts
- **Migration as a funnel**: `/cleanmanager-login`, `/fenster-login` capture
  pages, "vi flytter dine data", documented Previsto and SkvizBiz exports
- Industry landing pages per trade; problem-led pages (`/problems/*`)
- Named customer logos: A-Polering, D&B Multiservice, Andersen og Søn,
  Næstbedste Vinduespudser, Top Clean, Rudernes Konge, Tosset med Græs,
  Spark Service, CL Polering, Severinsens Polering, Effektiv Polering
- Free onboarding, 1–3 days

### Their published market thesis
- *"Regnskabet vandt, ruteplanen tabte"*: accounting digitalised because SKAT
  mandated it, auditors enforced it, and bookkeeping is semi-standardised.
  Operations didn't — no regulatory pressure, hyper-local variation
  ("en vinduespudser-rute i Aalborg ligner ikke en varmemester-rute i Odense"),
  constant exceptions. The whiteboard survived because software was worse.
  Four shifts are now breaking the stalemate: generational ownership change,
  customer expectations, hardware reliability, integration maturity.
- *"Konsolideringens år"*: they **concede integration works better inside one
  vendor** — "Når fakturering, timeregistrering, ordrestyring, telefoni og
  betaling ligger hos samme leverandør, virker integrationerne ofte bedre" —
  but argue consolidators drift upmarket and abandon SMBs, leaving room for
  "software til én specifik geografi og én specifik branche".

**Note that second thesis carefully: it is the strongest available argument
*against* Commlink's layered architecture, made by the competitor.**

---

## 4. The rest of the Danish field

| Vendor | Position | Relevance to Commlink |
|---|---|---|
| **Minuba** | Construction/trades, broad. Piecework, project management, **80+ grossist integrations** (AO, Stark, Flügger), payroll (Danløn, DataLøn). Minuba Plus from ~587 kr/md; **Minuba GO! free up to 2 users**. Manual drag-and-drop route planning, no lead module, no native GPS. | **Has a real, open partner API** — `partner@minuba.dk`, technical docs, explicitly "open to dialogue with both startups and established software companies". The most integration-friendly incumbent by a wide margin. |
| **Fenster** | Window cleaners only, **max 5 employees**. Subscriptions, routes, invoicing. No AI, no GPS. | Too small a segment; below Commlink's 10–20 employee target. |
| **Previsto** | Window cleaning + adjacent. Planning + accounting integration. No GPS, no leads. | ClientFlow migration target. |
| **SkvizBiz** | Older, window-cleaning-specific, built-in accounting, **no native mobile app**. | Legacy; ClientFlow migration target. |
| **Cleanmanager** | Established in cleaning, broader than window cleaning. | Adjacent vertical. |
| **FieldService.dk / Workmaker** | Danish FSM players. | Covered by ClientFlow comparison pages; not researched in depth. |
| **Sapera** | Ordrestyring-style system. | Minor. |

---

## 5. International reference points

| Vendor | What it proves |
|---|---|
| **Podium** (US) | The category leader for "shared SMS inbox for local business" as a **standalone layer**. ~$289–349/md Core, $449–499 Pro, per location. Webchat, Google reviews via SMS, bulk campaigns, automations, payments. **Proof the layer can be a business on its own, priced per location rather than per seat.** |
| **Front** | $25–105/seat/md. Broad customer-ops platform, 9,300+ companies. Horizontal, not vertical; no Danish trades fit. |
| **Missive** | $14–36/seat/md, leaner, email-native, 2–25 person teams. | 
| **Arrivy** | Positions explicitly as a **notification/communication layer across the job lifecycle rather than a replacement dispatch tool** — the closest international analogue to Commlink's strategy. |
| **mHelpDesk, Joblogic, Service Fusion** | All bundle messaging *inside* the FSM platform — the ClientFlow pattern, not the Commlink pattern. |

The prevailing international pattern is bundling. Podium and Arrivy are the
counter-examples that show the layer strategy can work.

---

## 6. Feature reality check

Legend: ● shipped · ◐ partial · ○ absent

| Capability | Commlink (today) | OS Hub | ClientFlow |
|---|---|---|---|
| Customer-scoped threading | ● (enforced by index) | ○ (case-scoped) | ● |
| Identity = address, not channel | ● (`AddressType` vs `Channel`) | ○ | ◐ (implied) |
| SMS | ● (Twilio) | ● | ● |
| Email | ◐ (blocked on provider decision) | ● | ● |
| Voice / calls in thread | ○ | ○ | ● (full PBX + IVR) |
| WhatsApp | ○ (seam exists) | ○ | ● (Enterprise) |
| Internal notes | ◐ (in progress) | ○ | ● |
| Assignment / ownership | ○ (planned) | ◐ (per-case staff) | ● |
| Statuses (open/closed/snooze) | ◐ (status now) | ○ | ● |
| Per-user unread | ● (`conversation_reads`) | ◐ (reply reminders) | ● |
| Real-time push | ● (Reverb, dev only) | ? | ● |
| Presence / typing indicators | ○ | ○ | ● |
| Templates with variables | ○ | ◐ | ● |
| AI drafting / summarisation | ○ | ○ | ● (with learning loop) |
| Customer portal | ○ | ○ | ● (all plans) |
| Upload links for photos | ● (slice 7) | ● (photos/docs) | ● |
| Archiving | ○ (slice 6) | ? | ● |
| Mobile app | ◐ (shell only) | ● | ● (strong) |
| Ops system underneath | borrowed (Ordrestyring) | native | native |

**Honest read:** on inbox features alone, ClientFlow is comfortably ahead today.
Commlink's advantages are architectural and strategic, not yet functional.

---

## 7. Differentiation strategy

### 7.1 The wedge: "keep your system, fix your inbox"
ClientFlow's entire funnel is *switch away from Ordrestyring*. That means data
migration, retraining 10–20 people, breaking payroll and grossist integrations,
and escaping a 12-month binding. It is a big, frightening, slow purchase with a
committee attached.

Commlink's purchase is small, fast and reversible. Nothing to migrate. Nobody
retrained. Invoicing, payroll, materials and time registration stay exactly where
they are. **This is the only structural advantage that ClientFlow cannot copy
without abandoning its own business model.**

Positioning line: **"Ordrestyring styrer sagerne. Commlink styrer samtalen."**

### 7.2 Beat OS Hub on the axis where it is architecturally wrong
Do not position against ClientFlow first — position against OS Hub, because that
is what the Ordrestyring customer is actually being sold.

The 30-second demo OS Hub structurally cannot match: *text the firm's number
from a phone that isn't on any open case, and watch it land as a named person
with two years of history — not as an orphan, not as a fourth thread.*

Concrete talking points, all backed by the existing schema:
- One live conversation per customer, enforced at the database level
- History follows the **address**, not the job — closing a case doesn't orphan
  the thread
- An unknown number becomes a person nobody has named yet, not an error
- Renaming/merging (`MergeCustomers`) and repair (`UnlinkIdentity`) never move
  messages
- Optional case linking — you *can* tie a conversation to a sag, you just aren't
  forced to

### 7.3 Price where both competitors are structurally weak
Reference prices in the buyer's head:
- OS Hub: **495 kr/md flat + 0,79 kr/SMS** ← the price to beat
- ClientFlow at 15 users (Enterprise): 1.199 + 15×229 = **4.634 kr/md**

Recommendation: **flat per-firm pricing with unlimited seats**, and SMS priced
at or below ClientFlow's 0,35 kr (OS Hub's 0,79 kr is more than double).

Why unlimited seats matters more than it looks: per-seat pricing makes firms
ration access, so the field staff — the people who most need to read the thread
— are the ones who don't get a login. ClientFlow cannot drop per-seat pricing
without gutting its revenue model. Commlink can be *"every employee, included"*
from day one. That single line reframes the whole comparison for a 15-person firm.

### 7.4 Win the field-staff surface — highest leverage unbuilt thing
`app/` is a shell today, and that is the biggest gap between Commlink's strategy
and its product. The differentiating behaviour:

> The customer replies → push lands on the **assigned** person's phone → they
> reply from the van in two taps → the office sees it in the same thread.

Commlink's per-user unread model (`conversation_reads`, inbound-only counting)
is genuinely better-designed for this than a shared read flag, and it is already
built. ClientFlow's comms are office-first; their app's messaging is
call/SMS-from-task-card, not a real shared inbox. This is a winnable fight.

**Prioritise the mobile inbox + push over archiving (slice 6).**

### 7.5 Multi-backend as insurance and as a moat
ClientFlow's own consolidation post concedes that same-vendor integration works
better. The counter is to make Commlink the thing that **survives the customer
changing ops systems**: the conversation history is the asset, and it stays put
whether the firm runs Ordrestyring, Minuba, or migrates between them.

Minuba's open partner API makes a second adapter genuinely tractable — and
`external_ref` (X2) plus the adapter pattern already anticipates this. Two
backends turns "we're a bolt-on to one vendor" into "we're the customer
communication layer for Danish trades".

### 7.6 Narrow, winnable AI — do not chase Cleo
Cleo has a real learning loop and a two-person team behind it that is shipping
fast. Do not compete feature-for-feature. Compete where Commlink has data
neither competitor has in combination: **the conversation plus live case state
from the ops system.**

The one feature worth building: a draft reply to *"Kommer I i dag?"* that answers
with the actual scheduled window pulled from the Ordrestyring case. ClientFlow
can only do that for jobs booked inside ClientFlow. OS Hub does no AI at all.

### 7.7 Danish-native table stakes
DAWA address validation, +45 normalisation, MobilePay, Dinero/e-conomic/Billy,
EU data residency, Danish-language UI. ClientFlow does all of this. It is not
differentiation — it is the cost of entry, and its absence would be
disqualifying.

---

## 8. Risks to name honestly

1. **Ordrestyring can close the gap with one release.** They own the data, the
   billing relationship and the customer. OS Hub is already adjacent; changing
   its threading key from sag to kunde is not a hard engineering problem for a
   79-person company. *Mitigation:* be enough better on comms UX that their
   version reads as a downgrade, and get to a second backend fast.
2. **The Ordrestyring API is thin and undocumented, with no webhooks.** Polling
   only. Partner access terms are unpublished. **This gates the entire layered
   strategy and is the single most urgent thing to resolve.**
3. **Channel conflict.** Commlink is a bolt-on that competes with an
   Ordrestyring add-on (OS Hub, 495 kr/md). Their partner programme monetises
   add-on product sales — they may simply decline.
4. **ClientFlow out-markets you.** Two founders, one of them full-time on
   marketing, already running 12+ competitor comparison pages, per-trade landing
   pages, problem-led SEO and migration capture pages. Assume they win the
   search results.
5. **The bundling thesis may be right.** ClientFlow's own consolidation argument
   is the strongest case against Commlink's architecture. "Layer" may be a wedge
   rather than a permanent position — worth having an answer for year three.
6. **Segment overlap is partial.** ClientFlow skews to recurring-visit service
   firms (window cleaning, cleaning, gardening); Commlink targets Ordrestyring's
   base (VVS, el, carpentry — job-based rather than subscription-based). The
   overlap is real but not total, and the job-based end is less well served.

---

## 9. Recommended next actions

1. **This week:** email `partner@ordrestyring.dk` (via `/bliv-partner/`) and
   `partner@minuba.dk` requesting API access and terms. Everything else is
   downstream of the answer.
2. Reposition the pitch explicitly against **OS Hub**, not against ClientFlow.
   Build the "text from an unknown number" demo.
3. Decide pricing: flat per-firm, unlimited seats, SMS ≤ 0,35 kr.
4. Re-prioritise the roadmap: **mobile inbox + push before archiving.**
5. Build the Ordrestyring sync **read-only, case-context-first** — cheap, and it
   powers both the demo and the one AI feature worth having.
6. Sketch the Minuba adapter early enough that the abstraction is real rather
   than aspirational.

---

## 10. Gaps in this research

- **Nothing behind the ClientFlow login was inspected.** Chrome had an
  authenticated session open at `app.clientflow.nu/leads`, but JavaScript via
  Apple Events is disabled in Chrome, so page contents could not be read. Enable
  *View → Developer → Allow JavaScript from Apple Events* to allow a read-only
  walkthrough of the actual UI.
- OS Hub's per-user access model, search, and whether it has any concept of
  assignment were not determinable from public pages.
- Ordrestyring's actual API surface (endpoints, auth, rate limits) is unverified.
- ClientFlow's customer count, revenue and funding are unknown.
- FieldService.dk and Workmaker were not researched in depth.
- Danish market sizing for 10–20 employee trade firms was not obtainable at that
  granularity; VVS/blikkenslager alone is ~3.619 companies (eStatistik).
