# Operational edge — assignment, ownership, booking

Research date: 2026-08-27. Third in the series with `competitive-landscape.md`
and `comms-differentiation.md`.

**Premise:** comms works. What small operational features produce a measurable
business edge?

**Short answer:** three numbers decide whether a 15-person trade firm makes money
from its inbox — **how fast the first reply goes out**, **whether unaccepted
quotes get chased**, and **how many "hvornår kommer I?" calls the office
absorbs**. Every feature below is judged on whether it moves one of those.

---

## 1. Assignment — right instinct, wrong mental model

Assignment is key. But the model to copy is **not** the support-desk routing
engine, and that distinction decides whether this helps or becomes overhead.

### 1.1 Why round-robin is the wrong answer at this scale
Standard shared-inbox routing assumes a support team of 10–40 agents handling
interchangeable tickets. A Danish trade firm has **2–3 people in the office** and
10–15 in the field. At that size:

- "Round robin distributes evenly; it doesn't distribute **wisely**."
- "Round robin quietly **drops conversations when everyone's offline**."
- Load balancing exists to protect agents from overload — not a problem when
  three people share the queue.

Building a rules engine here is enterprise theatre. It adds configuration
surface and solves a problem this segment does not have.

### 1.2 What the research says actually matters
The measurable failure mode in small shared inboxes is not *misrouting*. It is
**nothing owned and nothing chased**:

- Messages go unanswered "because no one is sure who owns them"
- Two people reply to the same message without realising
- Managers cannot see response times, workload, or **aging conversations**
- Best-practice benchmark: **an inbound message should have an owner within 5
  minutes**; the unassigned view should "trend toward zero by end of day"

So the feature is not *route intelligently*. It is **make unowned and stale
impossible to ignore**.

### 1.3 The auto-assignment rules that actually fit trades
Three rules, in priority order, no configuration UI required:

1. **Continuity (sticky) assignment — the default.**
   Whoever last handled this customer gets it. Sticky routing is a proven
   pattern: the customer doesn't repeat themselves, the handler already has
   context, rapport compounds on repeat customers. In trades this is stronger
   than in support — the svend who fitted the boiler *knows the boiler*.
   Standard safeguard: if that person is unavailable, fall through to the next
   available rather than stalling.

2. **Job-derived assignment.**
   If the customer has an active job in Ordrestyring with an assigned tech,
   assign the conversation to that tech. This is the single highest-value
   automatic rule available to you, and **only you can do it** — it requires the
   ops-system link that is your whole strategy.

3. **Fallback: the shared queue, aggressively surfaced.**
   Not round-robin. An unassigned conversation is a *visible alarm*, not a
   silently rotating parcel.

### 1.4 Per-channel assignment — push back on this one
Assigning ownership *per channel* would re-fragment exactly what your
architecture just unified. If Anna owns the SMS and Bo owns the email for the
same customer, you have rebuilt channel-scoped ownership inside a
customer-scoped thread, and the customer experiences two firms.

Two better axes, both already in your grain:

- **Inbox, not channel.** Route by *kind of work* — salg, service, klage — the
  way ClientFlow does with multiple inboxes each having its own address. That is
  a legitimate ownership boundary. Channel is how a message travelled; inbox is
  what sort of work it is. Your `Channel` vs `AddressType` split already says
  channel is not an organising principle — don't reintroduce it as one.
- **Channel as a priority signal, not an ownership signal.** An SMS to the main
  number at 22:00 is probably an emergency; an email is not. Let channel and
  time-of-day drive **SLA and alerting**, never *who owns it*.

---

## 2. Case linking — you are half right

You are right that **case-scoped threading is not an edge** — it is precisely
OS Hub's mistake ("alle beskeder knyttes til de enkelte sager"), and rejecting it
is your wedge. Do not organise the inbox by sag.

But do not discard the case link. **A case link is not an organising principle;
it is automation fuel.** Once a conversation knows the customer's active job, you
get, for free:

- **Auto-assignment** to the job's tech (§1.3, rule 2)
- **Auto-answering "Kommer I i dag?"** with the real scheduled window
- **ETA / on-my-way notifications** (§4) — impossible without job state
- **Trigger points**: job completed → review request; quote sent → follow-up
  timer (§3.2)
- **Evidence scoping**: a dispute pack per sag
  (see `comms-differentiation.md` §1.1)

Keep the model exactly as `CLAUDE.md` already has it — conversations group at the
customer level, with *optional* linking to a case. That is the correct call.
The case link is metadata that powers automation, never the threading key.

---

## 3. The two numbers that decide profitability

### 3.1 Speed to lead — the largest single edge available
The data here is unusually stark for a segment this unsophisticated:

- **78% of customers go with the first company that responds**
- Text response **under 60 seconds → 73% booking rate**; after 30 minutes →
  **4%** (2025 analysis, 2.847 contractor leads across HVAC, plumbing,
  electrical, tree services)
- Responding within 5 minutes makes you **21× more likely** to qualify a lead
  than at 30 minutes (MIT/InsideSales)
- **Median first-response time in home services is 42 minutes**
- **Only 12% of contractors** consistently respond within 5 minutes; a 2026
  study of 573 businesses found **74% miss the 5-minute window entirely**

The competitive gap is enormous and nobody in the Danish market is selling
against it. This is not a big build — it is a handful of small features:

- **Instant auto-acknowledge** on first inbound from an unrecognised number:
  *"Tak for din henvendelse — vi vender tilbage inden for 2 timer."* Sets
  expectation, starts the thread, buys the 78%.
- **Aging badges on the conversation itself.** Research-backed pattern: warn at
  50% of the response window, escalate at 75%. "Visual alerts on each
  conversation show exactly how much time is left… when a timer turns yellow,
  someone notices."
- **Unassigned queue with a 5-minute target**, visible and trending to zero.
- **After-hours auto-reply** with a real expectation, not silence.
- **Time-to-first-response as the headline metric** on the owner's view.

Sell it with the number: *"Din første besvarelse tager i gennemsnit 42 minutter.
Under 1 minut booker 73%. Over 30 minutter booker 4%."*

### 3.2 Quote follow-up — the largest recoverable revenue
- Contractors **lose 30–40% of estimates because nobody followed up past day one**
- **~80% of deals need 5+ follow-ups**; most contractors stop after one
- Automated follow-up closes **35–45% vs a 20–25% industry average**
- Median home-services firm adds **~$18.400/month in recovered revenue within
  90 days**; reported ROI 3,4:1 to 7,2:1
- **Text follow-ups get ~45% response vs ~6% for email**

The feature is small: a **"venter på kunden"** state with an automatic resurface
schedule. Which brings us to the mechanism that powers both §3.1 and §3.2:

### 3.3 The one model change worth making: *who owes the next move*
Almost no small-business inbox models this, and it is the highest-leverage small
optimisation available.

Today a conversation is open or closed. Add an orthogonal axis: **awaiting us**
vs **awaiting customer** vs **scheduled**. Best practice is explicit —
conversations parked on the customer, an internal team, or a date "should
re-open automatically when the trigger fires."

Derive it automatically: last message inbound → *awaiting us*. Last message
outbound → *awaiting customer*, with a timer. Then everything falls out of it:

- **Awaiting us** drives the SLA alarm and the unassigned queue (§3.1)
- **Awaiting customer** drives the quote-follow-up nudge (§3.2)
- The owner's dashboard becomes one honest number: *how many customers are
  waiting on us right now, and for how long*

This is a small schema change with an outsized product surface. Prioritise it.

---

## 4. Booking and the customer panel — your instinct is right, and it is proven

There is a company doing precisely your layered strategy, at scale, with
published numbers: **On My Way** (`tryonmyway.com`).

**Their positioning is your positioning.** A "customer-experience layer" on top
of existing WFM — Oracle Field Service, IFS, Salesforce, SAP FSM, Dynamics 365,
ServiceMax — through those systems' existing APIs. Explicitly: engineers keep
their normal workflow, the system **reads scheduling data and does not modify
it**, no rip-and-replace, no app install for customers, and no extra WFM licences
for office staff.

**Their published results:**

| Customer | Scale / platform | Outcome |
|---|---|---|
| Bosch UK | ~1.100 appointments/day, Oracle & IFS | **53% fewer ETA calls**, 79% engagement |
| Bosch EU | DE/AT/NL, IFS PSO | **35% call reduction**, 60–65% confirmation rate |
| Foxtel (AU) | Install & repair | **38% fewer no-shows** |
| E.ON | Energy, Europe | **19% better first-time completion** |
| Brinks Home | Home security | **34% fewer ETA calls**, 25% better first-time fix |
| Reliance Home Comfort | ~1,7m households | Lower call volume, higher CSAT |

They guarantee **35% call deflection within 90 days**.

The stated mechanism matters: *"Customers with no live ETA phone the contact
centre — the single biggest driver of avoidable call volume."*

### 4.1 What to take from it
Four features carry nearly all that value, and all four are small:

1. **"På vej" notification with a tracking link.** Triggered off job status.
   Kills the *"hvornår kommer I?"* call — the biggest time sink in a small
   Danish office. Branded link, no app, no login.
2. **Self-service rebooking.** Customer reschedules or cancels from the link
   instead of calling. Offer windows from the ops calendar; write the result back.
3. **Reminders.** SMS appointment reminders reduce no-shows **30–40%**;
   self-rescheduling from the reminder fills the freed slot instead of losing it.
   For field service a no-show is fuel plus a wasted slot.
4. **Feedback at point of service** (0–10 plus comment), which then feeds the
   review request (`comms-differentiation.md` §2.3).

### 4.2 The architectural rule
**Do not build a scheduler.** Read Ordrestyring's calendar, offer windows,
write back the confirmation. On My Way's whole model is "reads scheduling data,
doesn't modify it" — which is also the only version compatible with your
"keep your system" promise. Owning the calendar would make you a worse
ClientFlow.

---

## 5. Visitation — qualify before you spend a half-day

Your instinct here is good and under-served. A **besigtigelse costs a half-day of
a skilled person**, and firms commit to them off a two-line SMS. The Danish
market is already drifting toward video and online besigtigelse specifically to
avoid multiple wasted physical visits.

**Structured intake.** When an unknown number makes contact, the instant
auto-acknowledge (§3.1) carries a link that captures, without a login:

- address (DAWA-validated)
- what kind of work, in the firm's own categories
- **photos** — you already have the upload-link primitive from slice 7
- urgency: akut / denne uge / kan vente
- owner or tenant, and who approves the spend

By the time a human opens the conversation it is **qualified**, with photos. This
compounds three ways: the auto-response is instant *and* useful (§3.1), the
besigtigelse is booked only when worth it, and a quote can sometimes be sent
without a visit at all.

This is the highest-value use of the magic-link primitive, and neither competitor
does structured intake — ClientFlow's leads module is a Kanban board that staff
fill in, not a customer-facing intake form.

---

## 6. Ranked by (business edge ÷ effort)

| # | Feature | Moves | Effort |
|---|---|---|---|
| 1 | **Awaiting-us / awaiting-customer state** (§3.3) | Everything below depends on it | S |
| 2 | **Instant auto-acknowledge + after-hours reply** (§3.1) | Speed to lead | S |
| 3 | **Aging badges + unassigned queue** (§3.1) | Speed to lead | S |
| 4 | **Continuity + job-derived auto-assignment** (§1.3) | Ownership, no config | S–M |
| 5 | **Quote follow-up nudges** (§3.2) | Recovered revenue | S |
| 6 | **"På vej" + reminders + self-rebooking** (§4.1) | Call deflection, no-shows | M |
| 7 | **Structured intake link** (§5) | Wasted besigtigelser, speed | M |
| 8 | **Owner dashboard: response time, waiting count, chased quotes** | Proves ROI at renewal | S |

Items 1–3 and 5 are days, not weeks, and they are where the measurable edge is.

**Deliberately not on this list:** routing-rules engine, per-channel ownership,
case-scoped threading, owning the calendar. See §1.4, §2 and §4.2.

---

## 7. Why this wins the demo

The owner does not buy an inbox. They buy a number they can repeat to their
bookkeeper. Give them three:

- *"Jeres første besvarelse tager 42 minutter i snit. Under 1 minut booker 73%."*
- *"I mistede 30–40% af jeres tilbud, fordi ingen fulgte op efter dag ét."*
- *"Halvdelen af 'hvornår kommer I?'-opkaldene forsvinder."*

None of those require a platform migration, which is the entire point.

---

## Verify before relying on

- All conversion statistics above are **US/UK field-service data**. The mechanism
  transfers; the magnitudes should be treated as directional, not promised to a
  Danish customer in a contract.
- On My Way's guarantee and case numbers are **vendor-published marketing**.
- Whether Ordrestyring's API exposes job status and assigned tech at all — §1.3
  rule 2, §4 and the ETA feature all depend on it. This is the same gating
  question as `competitive-landscape.md` §9.1, and it now blocks even more.
- Whether writing a rebooking back to Ordrestyring is possible or read-only. If
  read-only, self-service rebooking degrades to "propose a time, office confirms".
