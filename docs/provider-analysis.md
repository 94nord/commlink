# SMS, MMS and email providers for Denmark — evidence

A supplier analysis for Commlink's two channels, done provider page by
provider page on 2026-11-03. It replaces guesswork with quotes: every claim
below either has a source behind it or is marked **not published**.

## What was tested

Four questions per provider, plus price:

1. **Do they sell a Danish number?** Which types, at what monthly cost.
2. **Does that number do two-way SMS?** Sending *and* receiving, with a
   webhook — not "we support two-way" in the abstract.
3. **MMS?** In Denmark specifically, both directions.
4. **Do they have email with two-way?** Meaning inbound mail parsed into a
   webhook, not just outbound sending with delivery events.

Plus: **where the data is processed**, since EU residency is a standing
requirement, and **what an SMS to a Danish mobile costs**.

**The method matters, because marketing copy is unreliable here.** DIDWW's
Danish mobile page is headed "Voice and SMS enabled mobile DIDs" while its
own capability table three lines below says *Inbound SMS: Not Supported*.
Several providers publish a confident platform-level claim ("our numbers do
SMS, MMS, Voice and WhatsApp simultaneously") that turns out to say nothing
about Denmark. So below, a **platform claim and a country-specific statement
are never treated as the same evidence**, and where only the former exists it
is marked as such.

## The matrix

| Provider | HQ / data | DK number | 2-way SMS | MMS | Email 2-way | SMS price to DK |
|---|---|---|---|---|---|---|
| **inMobile** | DK / Denmark | ✅ 8-digit virtual, 100 DKK/md | ✅ webhook | ❌ explicit no | ❌ outbound only | **0,289 DKK** out, **in free** |
| **GatewayAPI** | DK / Hetzner DE | ✅ €15/md + €15 setup | ✅ signed webhook | ❌ not published | ❌ outbound only | not published |
| **Bird** | US entity / EU region | ✅ priced per type | ⚠️ DK two-way = short code only | ❌ not mentioned | ✅ **inbound webhook** | not published |
| **Infobip** | HR / EU | ⚠️ not published | ✅ DK flag "Yes" | ⚠️ not published for DK | ✅ **MX + webhook** | gated, sales |
| **Twilio** | US / EU not published | ✅ mobile $15/md | ✅ yes | ❌ "converted to SMS" | ✅ SendGrid Inbound Parse | **$0.0592** out, **$0.0075** in |
| **Sinch** | SE / EU region | ❌ **voice-only, 0 SMS numbers** | ❌ | ❌ not in capability enum | ✅ Mailgun routes | ~$0.0431 (irrelevant) |
| **CM.com** | NL / EU | ⚠️ not published | ✅ generic, DK not published | ❌ not mentioned | ❌ not published | not published |
| **LINK Mobility** | NO (EEA) / EU for email | ⚠️ not published | ⚠️ generic only | ❌ not published | ❌ outbound only | not published |
| **46elks** | SE / — | ⚠️ not published | ✅ generic | ✅ product exists, no country list | ❌ no email product | (not requested) |
| **DIDWW** | LT / EU | ✅ but **no SMS on any DK type** | ❌ | ❌ | ❌ | — |
| **Telnyx** | US | ⚠️ voice only on DK page | ❌ not mentioned | ❌ | ❌ | — |
| **CloudTalk** | SK / EU | ✅ mobile, $20/md | ✅ "only type that supports two-way" | ❌ | ❌ | — |

✅ confirmed by a country-specific statement · ⚠️ platform claim only, or not
published · ❌ confirmed absent or stated unsupported

## Three facts about the Danish market

These are provider-independent, and they explain most of the table.

**1. MMS effectively does not exist for A2P in Denmark.** The clearest
statement comes from Twilio's own Denmark SMS guidelines, where the "Twilio
MMS support" row reads **"Converted to SMS with embedded URL"** — not MMS at
all, but an SMS carrying a link. inMobile is equally blunt: *"Det er derfor
ikke muligt at sende eller modtage MMS beskeder via et virtuelt nummer."*
Sinch's number API cannot even express MMS — its capability enum is
`SMS | VOICE`. This repository reached the same conclusion the expensive way
in `docs/inbox-plan.md` slice 7: the Danish carrier drops the picture before
any provider sees it, and every inbound arrives with `num_media: 0`.
**Changing supplier does not fix this.** Slice 7's photo upload links are
the workaround, and they are already shipped.

**2. RCS is not a substitute yet.** inMobile is the one Danish provider
pushing RCS as the rich-media answer, and their own status page says *"Ca.
5 % af de danske mobilbrugere kan modtage RCS beskeder"*, supported only by
carrier 3, Android only, with Norlys, Telenor and Nuuday *"i løbet af 2027"*
and iOS likewise 2027. It is *"primært til tests og pilotprojekter"*. Revisit
in 2027; do not build on it now.

**3. Sender ID registration is required, and takes 6 days.** Infobip's
Denmark row: `Sender Registration Required: LOCAL Yes | INTERNATIONAL Yes`,
`Duration in Days: 6`, needing company name, website, country, industry and a
message example. That is a per-firm onboarding lead time and belongs in the
runbook. (An earlier note in `docs/sinch-plan.md` recorded DK registration as
optional, on a general-market source. Infobip's provisioning table overrides
it.)

## Provider detail

### inMobile — best Danish-number story, no email, no MMS

A Danish company, data in Denmark, ISAE 3000. The only provider whose Danish
pricing is fully public:

- Virtual 8-digit number: **100 DKK/md**, plus a **289 DKK/md** platform fee.
- Outbound SMS to DK: **0,289 DKK**. Receiving: *"Det koster ikke noget pr.
  SMS, du modtager fra mobilbrugeren."*
- Inbound delivered as *"et HTTP GET eller HTTP POST webhook"*.
- 3 months minimum term, then 1 month's notice.

**The find that matters given the redirect requirement**: the virtual number
cannot take calls itself — *"kan som udgangspunkt ikke modtage opkald"* — but
*"Det er dog muligt at opsætte viderestilling på nummeret, så indgående
opkald automatisk bliver sendt videre til et andet telefonnummer i
virksomheden."* **Call forwarding on the SMS number is supported.** If
"voice" means a customer ringing the firm's number and reaching the
tradesperson's handset, inMobile covers it on one number.

Against it: **no inbound email** (the transactional email API is outbound
only; what they call reply handling is SMS-reply-forwarded-to-email, which is
a different thing), and **no MMS**. One documentation conflict worth
resolving: `/sms-api` says a virtual number is required to receive by
webhook, while `/docs/incoming-text-messages` offers a keyword on a short
code as an alternative.

### GatewayAPI — the strongest EU-sovereignty story

Danish, an ONLINECITY.IO brand, and the only provider making a jurisdictional
claim rather than a hosting one: the EU setup is *"hosted in a Tier 4 data
center by the German cloud provider Hetzner Online GmbH"*, with *"Shielded
from US CLOUD Act – under European jurisdiction only"* and *"100% of your
data stays inside the EU"*. ISAE 3000 and 3402 audited. Note the `.com` setup
is Google Cloud Europe and does **not** carry the CLOUD Act claim — the
distinction is theirs, and you would want the `.eu` endpoints.

- Danish virtual number: **€15/md + €15 setup**. Receiving: **free**.
- Inbound webhooks are **HMAC-SHA-256 signed** (`Signature: v1=<hex>` over
  the raw body), with exponential-backoff retries for 24 hours and a 5-second
  response deadline. That is a better-specified webhook contract than most.
- Per-SMS price to Denmark: **not published** — the table is script-rendered.
- Email: outbound API only; **no inbound published**.
- MMS: not published anywhere on the site.
- Voice/forwarding: **not published** — they are an SMS house.

### Bird — the only one that could plausibly do both channels

Danish numbers are priced per type: **Local $0.50, National $0.50, Mobile
$12.00, Toll-free $20.00** per month. Their Denmark destinations page says
`Two-way messaging: yes` and `Channels available: sms, whatsapp, voice`.

**Email is the standout.** Genuine inbound: *"Route replies from your domain
or a forwarding address straight into your app, complete with message content
and attachments."* Delivered via an `email.received` webhook and a
`/v1/email/inbound-messages` API, attachments included, up to 20 MB, retained
30 days. Receiving works either on a generated address
(`…@eu1.inbound.bird.com`) or on your own subdomain with DKIM — *"Use a
dedicated subdomain (inbound.acme.com), never your apex"*, which matches the
design already written into `docs/sinch-plan.md`. There is an **EU region**
(`eu1.platform.bird.com`).

**The gap, and it is the important one:** on Bird's Denmark page the only
sender listed as two-way is a **short code**; alphanumeric is one-way, and
the local/mobile/national numbers that *are* priced are not listed as two-way
senders. Their own docs warn *"Never infer SMS or voice from the type
alone."* So whether a DK **mobile** number can receive SMS at Bird is
unconfirmed — and short codes *"require allocation by Bird and cannot be
ordered through the numbers API"*, which is a different and slower product.

Also note: Bird.com Inc. is a **US entity** under the Data Privacy Framework,
despite the Dutch origin. EU regional infrastructure exists; corporate
domicile does not.

### Infobip — confirmed email inbound, everything else unpublished for DK

Email inbound is real and well documented: *"Infobip manages outbound
(sending) and inbound (receiving) email domains separately"*, with
*"Parsed messages are delivered through webhook for processing"*, an inbound
domain needing *"its own MX record configuration"*, and activation only once
*"The MX record is verified"* and the webhook configured. Replies route on
the `Reply-To` header. Charged per inbound message.

For Denmark the SMS side is confirmed (`2-way SMS supported: Yes`,
long numeric senders supported), but **number inventory, MMS and voice are
all unpublished for DK**, and pricing is gated behind the portal or sales.
Platform-level a VLN does *"SMS, MMS, Voice, WhatsApp"* and *"Shared VLNs are
not available for Voice services. If you need voice communication, you must
use a dedicated VLN."* Whether any of that is true in Denmark needs an
account manager.

### Twilio — the complete baseline, but the wrong jurisdiction

Everything works and everything is documented: DK mobile numbers
(+4552/+4593) at **$15/md**, outbound **$0.0592** per segment, inbound
**$0.0075**, two-way supported, short codes not supported in DK. SendGrid
Inbound Parse is the most thoroughly documented inbound-email mechanism of
any provider here — MX to `mx.sendgrid.net`, a multipart payload with
`headers`/`text`/`html`/`attachments`/`SPF`/`dkim`, 30 MB limit, optional raw
MIME.

The problem is the standing EU requirement: **EU data residency for Messaging
and SendGrid is not published**. An Ireland region exists for the platform,
but nothing states that SMS or SendGrid data can be pinned to it.

### Sinch — ruled out empirically

Confirmed on 2026-08-28 against their own Numbers API, not their marketing:
DK `capabilities=SMS` returns **0 numbers**; DK returns 10 mobile numbers at
€7 setup + €7/md, **all capability `VOICE` only**; DK LOCAL and TOLL_FREE
return nothing. Controls prove the API works — Sweden returns SMS numbers,
Great Britain returns numbers whose capability set is literally `SMS+VOICE`.
So dual-capability numbers are a real Sinch product and **Denmark is a
coverage gap, not a stock problem**. Their Mailgun arm remains a strong email
option independent of this.

### The rest, briefly

- **CM.com** (NL, *"EU. Sovereign by design"*): two-way SMS and an Email
  Gateway API exist, but **nothing** is published for Denmark, there is no
  MMS mention anywhere, and the email webhooks are for *events*, not inbound
  mail. Their developer docs list inbound SMS, WhatsApp, RCS, Telegram and
  Viber — and no email.
- **LINK Mobility** (Oslo — EEA, not EU): virtual long numbers *"for
  international two-way messaging"* and webhooks for *"received messages"*,
  but nothing Denmark-specific, no MMS product, and no inbound email. EU data
  centres are claimed **for the Email API only**; where SMS data sits is not
  stated.
- **46elks** (SE): numbers default to `capabilities=sms,voice`, landlines
  cannot do SMS, MMS is a real product with webhooks — but there is **no
  published country list for numbers or MMS**, and **no email product at
  all**, which rules them out of a single-supplier answer.
- **DIDWW** (LT): DK Mobile +45(92) and DK National +45(32) both report
  *Inbound SMS: Not Supported*. Voice, SIP, fax and porting only.
- **Telnyx**: the Denmark page lists inbound calling, emergency, fax, porting
  and PSTN replacement — **no SMS**.
- **CloudTalk** (SK): the clearest per-type DK breakdown anywhere — mobile is
  *"the only type that supports two-way SMS"*, with *"Full calling (inbound &
  outbound) + two-way SMS"* at $20/md. But it is a call-centre product, not a
  platform to build an inbox on, and there is no email.
- **Danish SMS-only houses** — SMS.dk / sms1919 (Compaya), ZumoSMS, CPSMS,
  SimpelSMS, SMS2GO — all offer two-way via shortcode or virtual number, none
  offers MMS or inbound email. They are the same shape as inMobile and
  GatewayAPI with less documentation.

## Market analysis — Infobip, Twilio, Bird, inMobile

Capability is half the decision. This half is about the companies, and it
reorders the shortlist. Researched 2026-11-03; company facts are sourced,
inferences are labelled.

### The criterion that actually matters

Switching provider is **cheap in code** — one transport class, which is what
slice 1 of `docs/sinch-plan.md` bought. Switching is **catastrophic in
numbers**. A tradesman's number is on the van, on the invoices and in every
customer's phone. If a provider withdraws Danish numbers, every firm loses
the number its customers know.

And this is not hypothetical. Sinch has Danish mobile numbers in stock today
and **not one of them does SMS** — a major provider simply does not offer the
product in this country. Coverage is a commercial decision suppliers make and
unmake.

So the question to rank on is not price or feature count. It is: **how likely
is this company to still be selling Danish numbers in five years?** On that
criterion the ranking inverts, and the biggest company is not the safest bet.

### Bird — best product fit, worst company risk

**Three rounds of layoffs in roughly 18 months:** 31% of staff (2023), 120
jobs in February 2025 — around a third of the company — and about 20% in May
2026. CEO Robert Vis described the 2025 round as *"not a cost-reduction
exercise"*, tying it to AI adoption. Glassdoor reviews describe staff
learning of termination from public announcements.

**The disqualifying item is the direction, not the cuts.** Dealroom's
coverage of the 2026 round is headlined *"Bird cuts 20% of staff and shifts
away from Europe as US customers take over"*, with the company reported to be
refocusing on the US, Singapore and Dubai. We need Danish numbers from a
company that is retreating from Europe. No exit from European sales has been
announced — but this is precisely the shape of a coverage withdrawal.

**A pricing model still being searched for.** At the February 2024 rebrand
they cut CRM prices 40–90% and sold SMS at a reported 90% discount explicitly
aimed at Twilio; by October 2026 they had moved again, to volume-based
pricing, dropping contact-based plans. Two reinventions in under three years
is not a stable basis for per-firm cost modelling.

**And the entity is American.** Bird.com Inc. is a US company certified under
the Data Privacy Framework, despite the Dutch origin. It passes a
data-residency reading of the EU requirement (there is a real `eu1` region)
and fails a jurisdictional one.

Against all that: Bird has the best product fit on paper — published Danish
number prices, DK two-way, and genuine inbound email with an EU region.
*Opinion: the product is the most attractive and the company the least
reassuring, and for an asset as sticky as a phone number, the company wins
the argument.*

### Twilio — healthiest company, wrong jurisdiction, highest price

The turnaround worked. Q3 2026: revenue about **$1.56bn, up 20%**, with
record non-GAAP operating income of **$326m** and full-year guidance raised.
Four layoff rounds between September 2022 and December 2023 plus a June 2025
restructure are behind it; headcount was 5,492 at 30 June 2026 and no 2026
layoffs were announced.

Three weaknesses, in order:

1. **EU data residency for Messaging and SendGrid is not published.** An
   Ireland region exists for the platform, but nothing states SMS or SendGrid
   data can be pinned to it. Against a standing EU requirement that is the
   blocker, and no amount of product quality fixes it.
2. **It is the most expensive option by a distance** — $0.0592 per outbound
   segment, against inMobile's 0,289 DKK (roughly $0.043). Bird built a whole
   repositioning on undercutting exactly this.
3. **Growth is decelerating** — HSBC models 2027 organic growth at 10%+
   against 2026's 15%, and the stock fell on the Q4 outlook despite the beat.
   *Opinion: a maturing public company under margin pressure is a company
   that prunes unprofitable country coverage, and Denmark is a small market.*

### Infobip — the opacity problem

The weakness here is structural and it shows up immediately: **you cannot
find out what it costs.** `/pricing/sms` returns HTTP 403, the price
calculator is script-rendered and empty, and the page says per-network
pricing is *"available in Portal"* with *"Contact sales"* throughout. Their
about and news pages also returned 403. A supplier whose public pages will
not tell a small buyer the price is a supplier that does not want small
buyers.

**Financially opaque too.** Private, PE-backed — about $200m from One Equity
Partners in 2020 at unicorn valuation. Revenue figures in circulation (€1.2bn
2021 → €1.735bn 2023) come from sales-intelligence aggregators, not filings.
**Profitability and debt: not found anywhere.** 3,500+ staff.

**PE backing has a clock on it.** A 2020 round implies an exit — IPO or sale
— and exits reliably change commercial terms. They are also acquisition-heavy
(OpenMarket 2020, Peerless Network ~$200m in 2022, SocketLabs in 2026). A
company still buying email infrastructure in 2026 is a company still
assembling its stack.

**Operationally:** sender registration takes **6 days per firm** in Denmark,
which is onboarding friction we would carry forever. And for Denmark, number
inventory, MMS and voice are all unpublished — the three things we most need
to know.

No layoffs or leadership churn found for 2024–2026, which is a genuine point
in their favour. *Opinion: the company looks stable; the relationship looks
unsuitable for our size.*

### inMobile — strongest fit, concentration risk

Confirmed from the Danish company register (CVR **31426472**): **INMOBILE
ApS**, anpartsselskab, founded 14 May 2008, Axel Kiers Vej 18L, 8270
Højbjerg, industry *Computerprogrammering*, and **14 employees**.

**That number is the whole risk.** Fourteen people would hold the phone
number of every customer firm we have. No published revenue, profit or
equity; founder-led by Søren Guldager since 2008, with no PE and no holding
company found — which is good for continuity of intent and bad for
resilience if one or two key people leave.

**The product is narrow**: no native voice (forwarding only), no MMS, no
inbound email, and RCS is not viable in Denmark until 2027 at the earliest by
their own status page.

**Documentation is the weakest of the four, and self-contradictory.** The
inbound webhook payload is not published, no signature scheme is documented,
and `/sms-api` says a virtual number is required for webhook inbound while
`/docs/incoming-text-messages` offers a keyword on a shared short code. By
contrast GatewayAPI publishes HMAC-SHA-256 signing, a 5-second deadline and
24-hour backoff. Writing a transport against inMobile means discovering the
contract by experiment.

**No contractual SLA found.** The 99.998% figure is marketing; no service
credits are published. Support is Mon–Thu 09–16, Fri 09–15, with a 24/7 line
for operations-critical issues. A status page exists (Better Stack); the
recent incidents listed are email-related, none for SMS.

Against that: **direct connections to all four Danish mobile operators** — 3,
Telenor, Nuuday and Norlys — EU-only hosting with European owners, an annual
Deloitte ISAE 3000 report, published pricing, and a business whose entire
existence is Danish SMS. *Opinion: on "will they still sell Danish numbers in
five years", a Danish company that does nothing else ranks above a Croatian
unicorn heading for a PE exit and a Dutch-American one leaving Europe.*

### Where that leaves it

| | Product fit | Company risk | EU fit | Price |
|---|---|---|---|---|
| **inMobile** | narrow but covers SMS + forwarding | **14 staff** | best (DK) | best |
| **Infobip** | unknown for DK | stable, opaque | good (HR) | unknowable |
| **Twilio** | complete | strongest | **fails** | worst |
| **Bird** | best on paper | **worst** | partial | unknown for DK |

The two risks are opposite in kind and neither is small: **inMobile might not
be able to**, and **Bird might not want to**. Infobip may simply not sell to
someone our size, and Twilio does not meet the data requirement at any price.

**Mitigation worth building toward.** `corporation_addresses` already holds
several addresses per firm and routes inbound by the number it arrived at, so
a migration can run two providers in parallel without downtime. That turns a
supplier failure from an extinction event into a project — **but only if the
numbers can move**, which is exactly the unresolved porting question above.
Until that is answered, provider choice is also a bet on never needing to
change it.

## Porting a Danish number in — Twilio, Bird, inMobile

Checked 2026-11-03. **None of the three publishes anything about porting a
Danish number onto their platform.** Not "no" — absent.

- **Twilio.** The Denmark Porting help article, the porting overview and the
  International Porting Process article all return empty JavaScript shells
  that cannot be read. The porting API is explicitly scoped to *"US
  non-toll-free phone numbers"*. The one useful signal is Portability API
  reason code **22133**: *"If the number is a US phone number, open a porting
  request through the Console... Otherwise, create a support ticket to port
  in a phone number from another country."* So non-US porting exists as a
  **manual, ticket-based** process — not impossible, just not self-serve.
  Reason code 22130 is the refusal: *"Twilio doesn't support the phone
  number's country, rate center, or carrier."*
- **Bird.** `/docs/guides/numbers/porting` returns 404. No page read mentions
  porting, transfer or moving an existing number. DK rental prices are
  published; portability is not.
- **inMobile.** No Danish porting vocabulary appears anywhere on the site
  (*portering, flyt nummer, eksisterende nummer*). The only ordering language
  is *"Bestil dit virtuelle nummer direkte hos inMobile"*. They do note that
  *"I nogle lande stilles der krav om lokal registrering, dokumentation eller
  en registreret virksomhed, før et virtuelt nummer kan oprettes"* — but say
  nothing about bringing one along.

### Why porting does not rescue the requirement

It moves the problem rather than solving it. Porting changes **which** number
the firm uses; it does not change **what a Danish number on that platform can
do**. Sinch proves the point: Danish mobile numbers are in their inventory,
buyable today, and every one is `VOICE` only. Country plus number type does
not determine capability — the carrier agreement behind it does, and a ported
number inherits the platform's capability, not its old one.

So porting only helps if the ported number ends up doing **two-way SMS *and*
call forwarding** — exactly the combination nobody has yet confirmed for
Denmark. And it carries its own sting: porting a tradesperson's existing
**mobile** number takes it off their handset. That is only acceptable if the
platform forwards calls back to a new private mobile, which puts us right
back at the same unanswered question.

**Therefore the question to put to sales is not "can you port a Danish
number?" but "what capabilities does a ported Danish number have on your
platform — two-way SMS, inbound voice, call forwarding?"** A cheerful "yes we
can port it" followed by "it is voice-only" is the trap, and it is precisely
the shape of the Sinch result.

### The one test that needs no sales call

Twilio exposes a **Portability API** that answers portable/not-portable for
one specific number:

```
GET https://numbers.twilio.com/v1/Porting/Portability/PhoneNumber/+45XXXXXXXX
```

Run it against a real Danish mobile and a real Danish landline separately.
The Console has a Portability Checker doing the same thing. This is the
Twilio equivalent of the `availableNumbers` query that settled Sinch, and it
costs nothing. It does **not** answer the capability question — only whether
the number can move.

## What this adds up to

**No single provider satisfies all four criteria for Denmark.** The binding
constraint is that the providers with real Danish numbers (inMobile,
GatewayAPI) have no inbound email, and the providers with real inbound email
(Bird, Infobip, Twilio/SendGrid, Sinch/Mailgun) either cannot confirm a
two-way Danish number or are in the wrong jurisdiction.

That makes the realistic shape **two suppliers, one per channel** — which is
exactly what ClientFlow does, and what this codebase is already built for:
`SmsTransport` and `EmailTransport` are independent seams, and
`corporation_addresses` is keyed by address type, so one supplier per channel
needs no redesign.

**The pairing I would test first:**

- **SMS + call forwarding: inMobile.** Danish company, data in Denmark,
  published pricing, two-way confirmed, and — decisively for the redirect
  requirement — forwarding on the SMS number. GatewayAPI is the close second
  and has the better sovereignty claim and signed webhooks, but has not
  published voice or forwarding at all.
- **Email: Sinch Mailgun or Bird.** Mailgun is already specced end to end in
  `docs/sinch-plan.md` slice 4 with EU region and route-based inbound; Bird is
  the equal-quality alternative with a cleaner inbound API. Nothing about
  Sinch's Danish number failure touches Mailgun.

**MMS should stay out of the requirement.** It is unobtainable in Denmark
from anyone, for carrier reasons no supplier controls, and the product
already solves the underlying need.

## Open items, in order

1. **inMobile: confirm call forwarding end to end.** Which caller ID does the
   tradesperson see — the customer's number or the Commlink number? If the
   latter, they cannot ring back, and the point of one number is lost.
2. **inMobile: resolve the webhook contradiction** (virtual number required,
   or keyword on a short code?) and get the inbound payload shape, signature
   scheme and retry behaviour, none of which is published.
3. **GatewayAPI: the per-SMS Danish price**, which is behind a script-rendered
   table, and whether they do anything with voice.
4. **Bird: can a DK mobile number receive SMS**, or is a short code the only
   two-way sender? This decides whether a single-supplier answer exists.
5. **Sender registration:** 6 days per firm at Infobip. Confirm the
   equivalent at whoever is chosen, and put it in the onboarding runbook.
