# Product ideas

A living backlog of ideas, ordered by business edge ÷ effort.

> **Rule: when an idea ships, delete it from this file.** This is a list of
> things not yet built, not a changelog. Git history is the record of what was
> done.

The reasoning behind these lives in:
- `docs/competitive-landscape.md` — who we're up against (Ordrestyring's OS Hub, ClientFlow)
- `docs/comms-differentiation.md` — channel and comms-level differentiation
- `docs/operational-edge.md` — assignment, ownership, booking

Effort: **S** = days · **M** = a week or two · **L** = longer.

**Blocked on one unknown:** several ideas below need Ordrestyring to expose job
status and assigned tech. Until partner API access is confirmed
(`partner@ordrestyring.dk`), treat those as unschedulable. They are marked
**⚠ needs Ordrestyring API**.

---

## Now — small, high leverage

### 1. Awaiting-us / awaiting-customer state · S
A third axis orthogonal to `status` and `conversation_reads`: does the firm owe
a reply? Unread is personal and clears when you *look*; this is objective and
clears only when someone *replies*.

- Derive from the last message's direction. `last_message_at` already gives the
  age for free — no new column needed for the timer.
- Denormalise `last_message_direction` onto `conversations`, written in the same
  two places that already maintain the pair: `touchLastMessage()` and
  `recomputeLastMessage()`. Keeps the hot `index()` query a column read, not a join.
- Add nullable `snoozed_until` for the third state (scheduled/parked).

Edge cases that decide whether it works:
- **Automated sends must not clear it** — only a *human-authored* outbound means
  we replied. Automated messages have no `user_id`; use that.
- **Notes must not clear it** — notes live in their own table and never touch
  `last_message_id`. Already correct; don't "fix" it later.
- **Anonymous conversations rank highest** — an unknown number awaiting reply is
  an unqualified lead.

⚠ Migration landmine: `CLAUDE.md` warns that altering `conversations` can make
SQLite rebuild the table and silently drop the `WHERE` clause from the partial
unique index enforcing one live conversation per customer. Re-assert it in the
migration (see `2026_08_23_000008_identities_belong_to_customers.php`) and add a
regression test.

**Load-bearing — ideas 2, 3, 5 and 8 all read from this. Do it first.**

### 2. Instant auto-acknowledge + after-hours reply · S
Auto-reply on first inbound from an unrecognised number: *"Tak for din
henvendelse — vi vender tilbage inden for 2 timer."*

Why: **78% of customers go with the first company that responds.** Text replies
under 60 seconds book **73%**; after 30 minutes, **4%**. Median first-response in
home services is **42 minutes**; only 12% of contractors beat 5 minutes.

Depends on #1 so the auto-reply doesn't mark the conversation as answered.

### 3. Aging badges + unanswered queue · S
Visible countdown on each conversation awaiting us — warn at 50% of the response
window, escalate at 75%. Plus a queue view with a 5-minute ownership target that
should trend to zero by end of day.

Benchmark: a message should have an owner within 5 minutes of arriving.

### 4. Continuity + job-derived auto-assignment · S–M
Two rules, no configuration UI:
1. **Continuity** — whoever last handled this customer gets it; fall through to
   next available if unavailable.
2. **Job-derived** — if the customer has an active job with an assigned tech,
   assign to them. ⚠ needs Ordrestyring API.

Fallback is the shared queue surfaced as an alarm — **not** round-robin, which
distributes evenly rather than wisely and silently drops conversations when
everyone is offline.

`conversations.owner_id` already exists and nothing writes it yet.

**Explicitly not doing:** a routing-rules engine (wrong scale for a 2–3 person
office), or per-channel ownership — that would re-fragment what the
customer-scoped thread just unified. Route by *inbox* (salg/service/klage) if a
boundary is needed; let channel drive priority, never ownership.

### 5. Quote follow-up nudges · S
Awaiting-customer + `snoozed_until` elapsed → resurface with a suggested nudge.

Why: contractors lose **30–40% of estimates because nobody followed up past day
one**. ~80% of deals need 5+ follow-ups; most stop after one. Automated
follow-up closes 35–45% vs a 20–25% average. Text follow-ups get ~45% response
vs ~6% for email.

### 6. Owner dashboard · S
Three numbers, nothing more: median time to first response, how many customers
are waiting on us right now and for how long, quotes chased vs unchased.

This is what gets renewed at contract time. Derived entirely from #1.

---

## Next — the differentiators

### 7. "På vej" notification + reminders + self-service rebooking · M
⚠ needs Ordrestyring API (read calendar; write back confirmation if possible).

- ETA/on-my-way message with a branded no-login tracking link
- SMS appointment reminder before the visit
- Customer reschedules or cancels from the link instead of calling

Why: On My Way runs this exact layered model on top of Oracle/IFS/Salesforce and
publishes **53% fewer ETA calls** (Bosch UK), **38% fewer no-shows** (Foxtel),
**19% better first-time completion** (E.ON). They guarantee 35% call deflection
in 90 days. SMS reminders alone cut no-shows 30–40%.

**Do not build a scheduler.** Read the calendar, offer windows, write back the
confirmation. Owning the calendar breaks the "keep your system" promise and
makes us a worse ClientFlow.

### 8. Structured intake link · M
The auto-acknowledge (#2) carries a no-login link capturing: DAWA-validated
address, job type, **photos**, urgency (akut / denne uge / kan vente), and
owner-vs-tenant plus who approves spend.

Why: a besigtigelse costs a half-day of a skilled person, currently committed off
a two-line SMS. Compounds three ways — the instant reply is also *useful*, visits
get booked only when worth it, and some quotes go out with no visit at all.

Generalises the existing `UploadLinkDialog` primitive (slice 7). Neither
competitor does customer-facing structured intake — ClientFlow's leads module is
a Kanban board staff fill in.

### 9. Godkendelse — the ekstraarbejde approval trail · M
A first-class approval message type: scope + price, approved by the customer via
a no-login link, written into the append-only `events` log with timestamp,
identity and the exact text shown at approval.

Why: under AB-Forbruger changes must be agreed **in writing**, and with no
written documentation **the contractor carries the burden of proof**. Thin
documentation produces substantial reductions of the contractor's claim.

This is the strongest idea in the research and nobody in the market does it. It
changes the buyer from the office manager to the owner: "nicer inbox" is a
preference, "you won't lose the next 40.000 kr dispute" is a budget line.

`EventRecorder` + the append-only `events` table (X1) is already an evidence
ledger. Message bodies surviving customer erasure is already the right retention
call.

### 10. Dispute-pack export · M
Exportable PDF of the complete ordered conversation for a customer or sag —
every message, approval and photo with delivery timestamps. Scope via
`external_ref` (X2).

Ship #9's capture before this. This is the thing that closes the sale.

### 11. Missed call → automatic text back · M
Forward the firm's number through Twilio, detect no-answer, drop an SMS into the
customer's existing thread. The reply lands in the inbox attributed to a known
customer with full history.

Why: ~62% of small-business calls go unanswered; ~85% who reach voicemail never
call back. Trades are the archetype — the person who could answer is on a roof.

**Do not build a PBX.** ClientFlow has a mature one (IVR, queues, ring
strategies, hold music, recording, DND). Build only the call→conversation bridge.

---

## Later — moat and hygiene

### 12. Consent typing on outbound · S
Type every outbound as *service* or *marketing*; hold consent state per identity;
block marketing sends to non-consenting identities; audit trail on the event spine.

Why: **markedsføringsloven §10** requires prior, specific, informed consent for
marketing SMS, and the "existing customer relationship" softening for email does
**not** apply the same way. Service messages to existing customers are fine until
an offer or discount is mixed in.

Cheap given the event spine, nobody markets compliance, and it gates #13 safely.

### 13. Trustpilot review request on job completion · M
⚠ needs Ordrestyring API (completion trigger). Gated by #12.

Trustpilot is Danish and dominant here, unlike Google in the US. Neither OS Hub
nor ClientFlow lists review generation at all. Ordrestyring already partners with
Anmeld Håndværker, confirming the category matters.

Verify first whether a review request counts as service or marketing under §10.

### 14. MobilePay betalingslink in the composer · M
Send a payment link from the conversation. Costs nothing extra to create beyond
normal MyShop transaction pricing. Closes the loop — agreement → work → approval
→ payment — in one thread.

Verify whether MyShop onboarding is per-firm paperwork, which decides if this can
be self-serve.

### 15. Company number, not personal mobiles · M
Every employee sends and receives on the **firm's** number from the app. The
customer only ever sees the number on the van. Offboarding becomes a non-event.

Why: history dies with the employee, the customer follows the technician to a
competitor, and approvals agreed by text never reach the job record.

ClientFlow goes the *opposite* way — a personal number per employee — which
recreates the fragmentation. Only works with flat per-firm, unlimited-seat
pricing.

Largely a consequence of the mobile app landing; listed separately because it's
the *pitch*, not just a feature.

### 16. RCS adapter · M
RCS Business Messaging is live in Denmark (verified branded sender, read
receipts, rich cards, automatic SMS fallback; iOS supports it).

It rides the **same phone-number address space**, so it lands in the existing
thread with the existing customer. `Channel::addressType()` and
`ChannelAdapter::addressType()` are already the seams.

Value is as much proof as feature: competitors need a migration, we need an
adapter. Read receipts also strengthen #9.

### 17. AI: answer "Kommer I i dag?" from real job state · M
⚠ needs Ordrestyring API.

Draft a reply using the actual scheduled window from the sag. ClientFlow can only
do this for jobs booked inside ClientFlow; OS Hub does no AI at all.

**Do not chase Cleo** more broadly — two founders shipping a daily-synthesis
learning loop with business rules. This one narrow feature is the winnable fight.

---

## Deliberately not building

| | Why |
|---|---|
| PBX / IVR / queues | ClientFlow has a mature one. Expensive, not why we win. #11 only. |
| Route optimisation, GPS, dispatch | Ordrestyring's job. Building it breaks the "keep your system" promise. |
| Invoicing, payroll, HR, time registration | Same. The layered position is the moat. |
| A Cleo competitor | Out-featured by design. #17 instead. |
| WhatsApp, for now | Danish trades run on SMS. Keep the `AddressType` seam, don't build the adapter. |
| Password-protected customer portal | Magic links (#8) are better UX and cheaper. |
| Case-scoped threading | OS Hub's mistake. Case link is automation fuel, never the threading key. |
| Routing-rules engine | Wrong scale for a 2–3 person office. |
| Per-channel ownership | Re-fragments the customer-scoped thread. |

---

## Health warnings

- Conversion statistics above are **US/UK field-service data**. The mechanism
  transfers; the magnitudes are directional and should not be promised to a
  Danish customer in a contract.
- On My Way's numbers are vendor-published marketing.
- Whether OS Hub sends via an alphanumeric sender ID — which cannot receive
  replies — is an **inference from Danish SMS defaults, not a verified fact**.
  Worth confirming; if true it is a decisive demo.
- Nordic operators block unregistered sender IDs (DK/NO/SE/FI). Register ours
  during onboarding before it bites in production.
