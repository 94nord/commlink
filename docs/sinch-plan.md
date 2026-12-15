# Sinch — Integration Plan

What it takes to run both channels on Sinch: **SMS on the Sinch SMS API**
and **email on Sinch Mailgun**. This is the answer to open question 1 of
`docs/email-plan.md` and the replacement for Twilio in
`docs/inbox-plan.md`'s SMS slice.

Same rules as the other plans: each slice independently shippable,
verification at the end, one slice worked to completion before the next. The
inbox core rule is audited every slice: **nothing in the core may know about
a specific channel** — and this plan adds a second rule alongside it,
**nothing in an adapter may know about a specific provider** (see binding
decision 4).

Open questions that need an answer before their slice starts are collected at
the bottom.

## Status — the phone supplier is being changed

**Requirement, as settled 2026-08-28: one Danish number carrying two-way SMS
and voice, with data processed in the EU. MMS was briefly a hard requirement
and has been dropped** — the evidence below shows it is unobtainable in
Denmark from anyone, and holding it would have eliminated every supplier that
can do the two things that matter. The `capability`/`capabilities` enums of
both providers' number APIs are worth noting on the way past: Sinch's is
`SMS|VOICE` and cannot express MMS at all, while Infobip's does include
`MMS` — so if it ever returns as a requirement, Infobip is where to ask.

**The original finding stands: the firm's number must carry both SMS
and voice.** Not as a future option — one number, both. That disqualifies
Sinch for the phone side, on its own published evidence, and the search for a
replacement is open. **Sinch Mailgun is unaffected and stays** — the email
half of this plan (slice 4) stands exactly as written.

### What was verified, vendor page by vendor page

The requirement *is* achievable in Denmark, but only on one number type.

| Supplier | EU? | Danish number with voice **and** two-way SMS | Evidence |
|---|---|---|---|
| **CloudTalk** (SK) | EU | **Yes — mobile only** | Publishes a per-type breakdown: DK mobile = "Full calling (inbound & outbound) + two-way SMS", and "the only type that supports two-way SMS". Local/fixed and toll-free are explicitly *not SMS capable*. $20/number/month, no documents. |
| **CommPeak** (IL) | No | Yes — mobile | "Danish virtual mobile numbers, supporting voice communication and two-way SMS." |
| **Sinch** (SE) | EU | **No** | Its own DK matrix marks *Voice + Messaging* unavailable on **every** DK number type. Separately, no DK number is currently in stock. Two independent disqualifiers. |
| **DIDWW** (LT) | EU | **No** | DK Mobile +45(92) and DK National +45(32) both report *Inbound SMS: Not Supported*. Voice, SIP, fax and porting yes; SMS no. |
| **Telnyx** (US) | No | **No** | DK page lists inbound calling, emergency, fax, porting, PSTN replacement — no SMS anywhere on it. |
| **Twilio** (US) | No | Unpublished | DK mobile exists (+4552/+4593, no documentation required) and DK two-way SMS is supported, but per-number capability is not published outside the console. US-headquartered either way. |
| **46elks** (SE) | EU | **Unverified — best fit** | `POST /a1/numbers` takes `capabilities`, **defaulting to `"sms,voice"`**, with `category: mobile\|fixed` and "Landline numbers can't have SMS capabilities" — so mobile carries both by design. Claims 48 countries, "no local presence, no paperwork", EUR 3/number/month. **DK availability is not published** (numbers are "call us"), but signup is self-serve, so an API call settles it in minutes. |
| **Infobip** (HR) | EU | **Unverified — now the leading candidate** | Docs are explicit: a **VLN** supports "SMS, MMS, Voice, WhatsApp", two-way, 1-3 days to set up, and **a dedicated VLN is required for voice** (shared VLNs are messaging-only). Per-country DK availability is not published — but, exactly like Sinch, they expose an inventory endpoint that settles it: `GET /numbers/1/numbers/available?country=DK&capabilities=SMS&capabilities=VOICE`, with a free trial account and a per-account base URL. Requests 10-12 in `scratchpad/bruno-sinch` are ready to run. |
| **CM.com** (NL), **LINK Mobility** (NO) | EU / EEA | Unchecked | LINK is Norwegian — EEA, not EU, which matters if the constraint is the supplier's jurisdiction rather than data residency. |

**The trap this exercise proved.** DIDWW's Danish mobile page is headed *"Voice
and SMS enabled mobile DIDs"* while its own capability table three lines below
says *Inbound SMS: Not Supported*. The header is template text applied to every
country. Vendor marketing copy is worthless here; only per-country capability
tables count, and several suppliers do not publish them at all.

### MMS both ways is a different kind of problem, and probably unobtainable

Added to the requirement after the table above was built. It does not behave
like the voice requirement, and the distinction matters:

**Voice + SMS on one DK number is a supplier problem** — solvable, because
CloudTalk demonstrably sells one. **MMS in Denmark is a carrier problem**, and
no supplier can solve it. This repository already established that, at cost,
in `docs/inbox-plan.md` slice 7: inbound MMS is fully built — `MessageAttachment`,
the media fetch, images in the bubble — and *cannot run on a Danish number*,
because "Twilio reports `mms: false` for `+45` numbers, and **the carrier
drops the picture before Twilio sees it** — every inbound message arrives with
`num_media: 0`."

That failure happens inside the Danish mobile network, upstream of any CPaaS.
Changing supplier does not move it. Nothing found in this search contradicts
it: Sinch's DK matrix has no MMS row at all, DIDWW's DK capability tables list
inbound SMS and A2P/P2P SMS but no MMS line, Telnyx's DK page never mentions
it, and CloudTalk's per-type DK breakdown offers SMS and WhatsApp but not MMS.
46elks does sell MMS as a product, and is the one candidate worth asking —
but its MMS documentation states no country coverage whatsoever, and it is a
Swedish company whose MMS business is presumably Swedish.

**This is also already solved in the product.** Slice 7's photo upload links
exist for exactly this reason, and the same slice records why WhatsApp
(Denmark skews to Messenger) and RCS (registration, review, silent fallback
to SMS with no inbound media) were rejected as alternatives. A customer sends
photos today, on every phone, with no vendor involved.

So before MMS is allowed to drive the supplier choice, the question to settle
is whether the requirement is *MMS the protocol* or *the customer can send us
a photo*. The second is shipped. The first may be unbuyable in Denmark at any
price, and letting it filter the shortlist could eliminate every supplier that
can do the two things that are actually achievable.

### Voice means call forwarding, not a voice platform

Clarified 2026-08-28: the reason the number must take calls is **redirect** —
a customer rings the firm's Commlink number and it forwards to the
tradesperson's own mobile. One number on the van, on the invoice and in the
customer's phone; the inbox owns the texts, the handset still takes the
calls.

That is a materially smaller requirement than "voice", and it widens the
field. What is needed is inbound voice plus forwarding. What is *not* needed
is a voice API, IVR, call recording, SIP infrastructure or a softphone —
none of which this product will ever call. **46elks sells precisely this as a
product** ("Dynamic Call Forwarding"), on numbers whose `capabilities`
default to `sms,voice`; CloudTalk's DK mobile does full calling plus two-way
SMS. Two things to settle when asking, because forwarding has its own
economics and its own trap:

- the forwarded leg is billed per minute, so a firm that gets a lot of calls
  pays for both legs of every one;
- **which caller ID the tradesperson sees** — the customer's number or the
  Commlink number. If it is the latter, they cannot ring the customer back
  from their own phone, and the whole point is lost.

### Infobip's Danish SMS coverage, from their own country table

- **2-way SMS: supported.**
- Long numeric senders: supported, local and international.
- Number portability: yes. Mandatory opt-out: no.
- **Sender registration is required — 6 days**, needing company name,
  website, country, industry and a message example. That is a per-firm
  onboarding lead time, and it belongs in the runbook.

This **corrects an earlier note in this document**: DK sender-ID registration
was recorded as optional on the strength of a general-market source. Infobip's
own provisioning table says it is required. Treat the earlier line as wrong.

What their site does *not* answer is whether a Danish VLN also carries voice.
The platform docs say a dedicated VLN does SMS, MMS, Voice and WhatsApp and
that voice requires a dedicated rather than shared VLN, but that is
platform-level; there is no per-country voice coverage page, and the SMS
table carries an explicit caveat that it "does not reflect full Infobip
coverage". That question needs their account manager or their inventory API.

### What a Danish competitor actually does — and inMobile

ClientFlow's published sub-processor list is worth reading closely, because
it is a serious Danish product answering the same market:

| Purpose | Sub-processor | Location |
|---|---|---|
| Transactional email | Resend Inc. | EU + USA, SCC + DPF |
| **Outgoing** SMS | inMobile ApS | **Denmark** |
| Telephony — SIP trunk and call transport | Redspot Ltd | Gibraltar, SCC |

**They did not solve the one-number problem; they sidestepped it.** SMS is
listed as *udgående* — outbound only — and telephony is a separate SIP trunk
with its own numbering. Three suppliers, three channels, no single number
carrying more than one of them, and no MMS anywhere. An independent Danish
team reached the same conclusion this research did.

It is also a competitive observation worth keeping: outbound-only SMS cannot
run a two-way shared inbox. Customers replying is the whole of
`docs/product.md`'s thesis.

**inMobile is the find.** Contrary to the earlier note in
`docs/email-plan.md` that the Danish aggregators are one-way, inMobile sells
a **Danish 8-digit virtual number with real two-way SMS** — "modtageren kan
svare direkte på beskeden", sold for support, booking and 2-vejs
kommunikation — behind a REST API that explicitly sends *and* receives, with
data in **Denmark** and an ISAE 3000 report. On the data-residency test that
beats every CPaaS in the table above, and it is a Danish company selling to
Danish firms, which is its own kind of trust with this customer base.

What it does not have: **voice**, and **MMS**. Its rich-media channel is
**RCS**, not MMS — which is now the fourth independent Danish-market source
saying A2P MMS does not meaningfully exist here. If the underlying need is
"the customer can send and receive pictures", the Danish answers are RCS or
the upload links already shipped. `docs/inbox-plan.md` slice 7 rejected RCS
in the Twilio era (sender registration, Google and carrier review, silent
fallback to SMS with no inbound media); that judgement is worth re-testing
against a Danish supplier who sells RCS as a domestic product.

**How ClientFlow shows one number for both SMS and calls.** They almost
certainly do not have one number technically — they present one. Denmark
requires **no pre-registration of SMS sender IDs**, and numeric sender IDs
are permitted, so a gateway will send with `afsender` set to any 8-digit
string. Set it to the digits of the number your SIP trunk already owns, and
the customer's handset shows one number: the text appears to come from it,
and tapping *call* reaches it, because voice really does route there. Two
independent services, one identity on the screen. This is legitimate — the
number is theirs — and it is not spoofing.

It also explains the "Udgående" in their DPA exactly. A numeric sender ID
that is not a number the SMS gateway actually controls has **no return
path**: a customer's reply is addressed to a number whose SMS route is a SIP
trunk with no messaging, so it is dropped upstream. One-way is not a choice
they made; it is what the trick costs.

**Which is why it does not transfer to Commlink.** Inbound replies landing in
a shared inbox is the product. The presentation trick delivers precisely the
half we cannot use.

**The sharp question it does open**, and the one worth putting to inMobile
before anything else: *can inMobile terminate inbound SMS on a number we
already own and host for voice elsewhere* — "eget nummer" with MO routing
back to our webhook? That is domestic text-enablement, the same model Sinch
sells only in the US and Canada. If a Danish gateway offers it, the
requirement is met in full: one real number, two-way SMS from inMobile, voice
from a SIP trunk, all data in Denmark. If no Danish gateway offers it, then
one-number-does-everything is confirmed unbuyable here and the requirement
has to move.

**Cheap empirical check, before any sales call:** text ClientFlow's number
and see whether anything comes back. Thirty seconds, and it settles whether
the reasoning above is right.

**So can the split combination work?** As an architecture, yes, and this
codebase already supports it — `SmsTransport` and `EmailTransport` are
independent seams and `corporation_addresses` is keyed by address type, so
one supplier per channel needs no redesign. Against the requirement as
written, no: it puts SMS on one number and voice on another. And CLAUDE.md's
own rule bites here — *an identity is an address, not a transport* — so the
day voicemail is ingested, a separate voice number becomes a second identity
for the same person, which is exactly the fragmentation the model exists to
prevent.

### What this costs us

Very little, which is the point of the seam. Slice 1 is provider-neutral by
construction and is unaffected. Slice 2 is one file
(`SinchSmsTransport`) plus a config block, a console command and their tests —
a day's work to re-point at whichever supplier wins, and the `SmsTransport` +
`OutboundSms` contract it was written against does not change. Slices 4-6
(Mailgun, delivery outcome, per-firm usage) never depended on the SMS
provider.

### The requirement as it now stands, and what it leaves

Settled 2026-08-28: **the number must carry two-way SMS, two-way MMS and
voice**, and **"EU" means the data is processed in the EU** — supplier
ownership does not matter, which re-admits Twilio (Irish region) and LINK
Mobility (Norway, EEA under GDPR adequacy).

Widening the EU test helped. Adding MMS as a hard filter empties the
shortlist anyway:

| Supplier | DK MMS both ways | Evidence |
|---|---|---|
| **Twilio** | **No** | MMS sends and receives in the **US and Canada only**; the sole outbound exception outside them is Australia. Denmark is not covered. |
| **Sinch** | **No** | Its DK capability matrix has no MMS row at all — the channel is not offered in Denmark in any form. |
| **DIDWW** | **No** | DK Mobile and DK National list inbound SMS and A2P/P2P SMS and nothing else. No MMS line; and inbound SMS is itself Not Supported. |
| **CloudTalk** | **No** | Its DK mobile type — the one number type that does carry voice and two-way SMS — offers SMS and WhatsApp. MMS is absent from all five DK types. |
| **Telnyx** | **No** | No SMS on DK at all, so MMS does not arise. |
| **46elks** | **Unknown** | Sells MMS as a product with a real API (`image` parameter, 320 kB payloads, MMS-enabled numbers with webhooks) but its MMS documentation states **no country coverage whatsoever**. A Swedish company whose MMS business is presumably Swedish. The one remaining thread. |

Underneath all of it sits this repository's own finding, which is
carrier-side and therefore supplier-proof: Danish carriers drop inbound MMS
media before any provider sees it (`docs/inbox-plan.md` slice 7).

**So under the requirement as written, no supplier qualifies for Denmark.**
That is not a procurement problem to be solved by looking harder; it is the
market. Two threads remain, and both should be pulled before the requirement
is treated as final:

1. **46elks**, directly: does MMS work to and from a Danish number, and can
   they sell a DK mobile number at all? Free self-serve signup, so the SMS
   and voice half is answerable in minutes; MMS needs an email.
2. **"Twilio Global MMS"**, a product whose documentation would not load
   during this search. Products with that name generally *convert* an MMS
   into an SMS carrying a hosted link rather than delivering true MMS — which
   is functionally what slice 7's upload links already do, without a vendor.
   Worth confirming before assuming either way.

If both come back negative, the choice is between dropping MMS from the
requirement and dropping Denmark from the product. Voice is worth a separate
thought at that point too: it is currently a requirement on the *number*
while no voice feature is being built, and "must support it" and "must use
it" have different answers — the second changes the product.

## Status — paused before slice 3

> **Update 2026-12-09: slice 2 has been removed from the code.**
> `SinchSmsTransport`, `app:sms-dry-run`, their tests, the `services.sinch`
> config block, the `SINCH_*` / `INBOX_SMS_DEV_ALLOWED_RECIPIENTS` /
> `INBOX_SMS_TTL_HOURS` / `INBOX_SMS_MAX_MESSAGE_PARTS` variables and the
> `sms_recipient_not_allowed` message are gone; it was never committed.
> `log` is again the only `SMS_TRANSPORT`. Slice 1 (Twilio deleted, adapter
> provider-neutral, `OutboundSms`) stays. Slice 2 below is unticked and is
> the plan to rebuild from — for Sinch, or adapted to whichever SMS provider
> is chosen (`docs/provider-analysis.md` recommends inMobile).

**Slices 1 and 2 were done and verified** (310 tests). Twilio is deleted, the
SMS adapter is provider-neutral, and `SinchSmsTransport` + `app:sms-dry-run`
were built and unit-tested against a faked HTTP client.

**Work is deliberately paused before slice 3**, pending one answer: Sinch is
showing **no Danish number available to buy**. That is open question 1, and
it is the only question here that can invalidate the provider choice rather
than merely shape it — an SMS product for Danish trade firms that cannot
obtain a Danish number has no product. Building more Sinch-shaped code
before it is answered risks work that would have to be redone, so it waits.

Nothing is lost if the answer is good: slices 3–6 are unchanged and ready to
start. Nothing much is lost if the answer is bad either — the adapter seam
means a different provider is one transport plus one webhook controller, and
slices 4–6 (Mailgun, delivery outcome, per-firm usage) do not touch Sinch at
all.

### One email to Sinch covers all of it

Five things, all sales-gated, none of them code. Asking them together is the
difference between one round trip and five:

1. **A Danish number — the mobile type.** The blocker. See open question 1
   for the three likely reasons none are showing self-serve, and decision 8
   for why mobile rather than national or local.
2. **Move the account to the EU region.** Accounts are created in the US by
   default; `eu.sms.api.sinch.com` and data in Ireland and Sweden are
   binding decision 1, and slice 2 cannot be verified without it.
3. **Does an SMS service plan expose a callback signing secret?** The
   documentation offers only Basic auth or OAuth 2.0 on the callback URL,
   while the official SDKs ship an HMAC verifier. Open question 2, and it
   shapes slice 3's middleware.
4. **The DK rate card at our volume**, plus monthly number rental — and
   whether Sinch SMS and Mailgun can land on one invoice or are contracted
   separately. Open question 3.
5. **Retention:** how long Sinch keeps message records, whether it is
   configurable, and what a customer erasure on our side should trigger on
   theirs. Open question 4.

## Where this starts from

The seams are already built. `ChannelAdapter` + `ChannelRegistry` +
`SmsTransport`/`EmailTransport` were put in exactly for this, and the email
adapter's `receive()` was deliberately written against a flat,
provider-neutral payload because the provider was undecided. So the surface
this plan actually touches is small:

| Today | Becomes |
|---|---|
| `TwilioSmsTransport` | `SinchSmsTransport` (plain `Http`, no SDK) |
| `TwilioWebhookController` + `VerifyTwilioSignature` | `SinchSmsWebhookController` + `VerifySinchSignature` |
| `SmsChannelAdapter::receive()` reading `From`/`To`/`Body`/`NumMedia` | flat neutral keys, provider naming moved into the controller |
| `MailEmailTransport` (SMTP via Laravel mailer) | `MailgunEmailTransport` (HTTP API) — `mail` kept for Mailpit |
| *(nothing)* | `MailgunInboundController` + `VerifyMailgunSignature` |
| *(nothing)* | `app:verify-email-dns` against Mailgun's domain API |
| *(nothing)* | delivery outcome on `messages` + a DLR/bounce webhook |
| `services.twilio.*` (sid, token, region, edge, key, secret) | `services.sinch.*` + `services.mailgun.*` |

Everything above that line — conversations, identities, threads, messages,
modules, `ChannelAvailability`, the whole of `web/` — is untouched.

## Binding decisions

1. **SMS: the Sinch SMS API (XMS), EU region.** `POST
   https://eu.sms.api.sinch.com/xms/v1/{service_plan_id}/batches`, bearer
   token. Not the Conversation API: it is Sinch's own channel abstraction —
   apps, contacts, conversations — and we already have ours. Layering
   Sinch's model under ours would mean two ideas of what a conversation is,
   with contact records living at the provider that our `Customer` would
   have to be kept in step with. The SMS API is the thin one, and thin is
   what an adapter wants underneath it.

   **EU, everywhere, without exception** — `eu.sms.api.sinch.com` for Sinch
   (customer data in Ireland and Sweden), `api.eu.mailgun.net` and
   `mxa.eu.mailgun.org`/`mxb.eu.mailgun.org` for Mailgun. Danish trade firms
   handing us their customers' phone numbers and mail is the whole product;
   a US-region datastore under it is not a trade-off we are willing to
   discuss. Mailgun provisions EU domains under the same account and billing
   plan, so that half is a configuration choice. **Sinch is not** — accounts
   are created in the US by default and moving is an account-manager request
   with lead time, so it is the one prerequisite worth raising today. Until
   it lands, slice 2 can be written but not verified.
2. **No PHP SDK.** Sinch publishes SDKs for Java, .NET, Node and Python;
   there is no first-party PHP package on Packagist. That suits us —
   `MailEmailTransport` already established "no provider SDK, just HTTP" as
   the house preference. Both transports use Laravel's `Http` client.
   Practical consequence: the SDKs are still the best *documentation* we
   have (`developers.sinch.com` renders client-side and is hard to read
   without a browser), and `sinch/sinch-sdk-node` carries the authoritative
   payload shapes quoted below.
3. **Email: Sinch Mailgun, EU region, over the HTTP API — not SMTP.**
   Mailgun's SMTP credentials are issued **per sending domain**, and we
   have one sending domain per firm. A single global `MAIL_USERNAME` /
   `MAIL_PASSWORD` cannot serve them, so SMTP would force either
   per-corporation stored credentials or a runtime-built mailer per send.
   The HTTP API takes one account key and puts the domain in the path
   (`POST /v3/{domain}/messages`), which is exactly the multi-tenant shape
   we need. `Message-ID`, `In-Reply-To` and `References` survive as `h:`
   parameters, so the threading work from `docs/email-plan.md` slice 4
   carries over untouched. Mailjet, the other Sinch-owned option, was
   considered and rejected: its inbound is the Parse API rather than routes,
   and its centre of gravity is marketing email rather than transactional.
4. **Adapters go provider-neutral; provider field names live in the webhook
   controller and nowhere else.** `SmsChannelAdapter::receive()` currently
   reads Twilio's `From`/`To`/`Body`/`NumMedia`/`MediaUrl{i}`, so its
   docblock's claim that "every SMS-shaped assumption is in this file" is
   really "every Twilio-shaped assumption". The email adapter got this
   right by accident of the provider being undecided. Make SMS match:
   `receive()` takes `from`/`to`/`body`/`media`, and
   `SinchSmsWebhookController` is the only file that has ever heard of
   Sinch. This is what makes the *next* provider change a one-controller
   change, and it keeps `_test/inbound-sms` honest.
5. **A firm's mail lives on a subdomain, never the apex.**
   `svar.firma.dk` (or `inbox.`, `kontakt.` — the firm picks), MX'd to
   `mxa.eu.mailgun.org`/`mxb.eu.mailgun.org`, with SPF and DKIM on the same
   subdomain. Pointing `firma.dk`'s MX at Mailgun would take over the
   firm's real staff mail, and sending as `@firma.dk` while DKIM-signing
   `svar.firma.dk` breaks DMARC alignment. One subdomain that is both the
   sending domain and the receiving domain keeps alignment trivially true
   and leaves the firm's Google Workspace alone. **This is the single most
   dangerous step in the whole onboarding** and belongs in the runbook in
   capitals.

   **Superseded 2026-12-15 — the subdomain is now the variant, not the
   default.** `docs/email-plan.md` decisions 3 and 13: the firm keeps
   `firma.dk` and its mailbox; `firma.dk` is added to Mailgun as a
   *sending* domain only (DKIM on `firma.dk` itself, so alignment holds —
   the problem above was signing with a *different* domain, and MX is still
   never touched), and inbound arrives by the firm forwarding its address
   to a random ingest alias on our own Mailgun receiving domain. The route
   in decision 6 is unchanged — `recipient` now names the alias. The
   subdomain set-up above stays as the option for a firm that cannot or will
   not forward.
6. **One Mailgun route for every firm, not one per firm.** A `catch_all()`
   route forwarding to our one inbound webhook, with the corporation
   resolved from the `recipient` field — which is the mirror of how inbound
   SMS resolves by the number it was sent to, and the rule
   inbound SMS has always followed. This matters commercially:
   Mailgun's Basic plan caps routes at five, and a route per firm would put
   us on a bigger plan for no reason.
7. **Delivery outcome becomes first-class.** Today `SendOutboundMessage` is
   synchronous and a provider refusal surfaces as a validation error in
   front of the person typing — which is right, and stays. But a message
   *accepted* by Sinch and later undelivered, or an email that bounces, is
   currently invisible: the firm believes the customer was told about the
   visit. With both providers giving us a delivery callback, there is no
   longer an excuse. Slice 5.
8. **Each firm gets a new Danish virtual number. That is the model, not a
   stepping stone.** Sinch's SMS hosting — text-enabling a number whose
   voice stays with the existing carrier — is **US and Canada only**, and
   excludes mobile numbers even there. A Danish firm cannot keep texting on
   the mobile in the owner's pocket, and the only alternative Sinch offers
   is a full port, which takes that number off the handset. Nobody is going
   to do that. So `docs/product.md`'s MVP line — "a dedicated SMS number per
   firm" — is the permanent shape of the product, and **"keeping the firm's
   existing phone number" comes off the roadmap entirely** rather than
   sitting on it as later work: carrying it as a future item would keep
   inviting designs that assume it arrives. Numbers are bought in the Sinch
   dashboard and recorded with `app:attach-address`, exactly as with Twilio;
   the Numbers API can automate that later and is not in this plan.

   **Buy the mobile type.** Sinch's DK matrix supports two-way messaging on
   local, national and mobile alike, but the rest separates them: Denmark
   requires no service registration for mobile numbers while national ones
   are registration-gated, geographic/local DK numbers are thin to
   non-existent in wholesale inventory, and a mobile number is what a Danish
   customer expects to be texting anyway. Number portability is marked
   unavailable on DK mobile, which costs us nothing — decision 8 already
   says no firm brings a number in.
9. **Dedupe is ours, on both sides.** Sinch's batch send has no idempotency
   key — the request model has `client_reference`, `send_at`, `expire_at`
   and a dozen other fields, and nothing that makes a retry safe. That was
   a stated criterion in `docs/email-plan.md`'s open question 1 and Sinch
   fails it. It only bites once outbound moves to a queue
   (`docs/email-attachments-plan.md` slice 5), and the answer there is a
   send-side guard of our own: a unique key per `messages.id` checked
   before the HTTP call, not a provider feature. Inbound needs the mirror
   image, and there the providers *do* give us handles: Sinch's `id` on
   every MO, Mailgun's `token` on every route POST.

## What the Sinch SMS API actually gives us

Authoritative shapes below are from `sinch/sinch-sdk-node`, which is
generated from the same spec the docs render.

**Endpoint and auth.** `https://{region}.sms.api.sinch.com/xms/v1/{service_plan_id}/…`
with `region` one of `us`, `eu`, `au`, `br`, `ca`; EU customer data sits in
Ireland and Sweden. **Accounts are created in the US by default** — moving to
EU is an account-manager request with lead time, not a config line, which is
why decision 1 makes it slice 2's prerequisite. Auth is
`Authorization: Bearer {api_token}`.

**Sending** (`POST …/batches`, `type: mt_text`). What we use:

| Field | Use |
|---|---|
| `to` (array), `from`, `body` | the message |
| `client_reference` | **the per-corporation grouping key** — echoed back in every delivery report |
| `delivery_report` | `per_recipient_final` — one callback per recipient, final state only |
| `max_number_of_message_parts` | set it **always**: `number_of_message_parts` only appears in the DLR when this was set, and segments are what we are billed on |
| `callback_url` | per-batch override of the service plan default; not needed, but useful if DLRs ever need their own endpoint |
| `expire_at` | worth capping: default and maximum is 3 days, and a text about a visit that lands two days late is worse than one that never lands |

Response carries `id` — the batch id, which is what goes into
`channel_data` where `message_sid` sits today.

**Inbound (MO).** JSON POST to the service plan's callback URL:

```
type          mo_text | mo_binary | mo_media
id            Sinch's id for this inbound message
from          the customer's number
to            the firm's number  ← what identifies the corporation
body          text (a string on mo_text; an object on mo_media)
received_at   ISO-8601, when Sinch got it
sent_at       ISO-8601, if the operator provided it — better than received_at
operator_id   MCC/MNC, if known
```

Two notes. `sent_at` is a real improvement over Twilio, whose inbound
webhook carries no send timestamp at all —
`SmsChannelAdapter::receive()`'s `CarbonImmutable::now()` becomes
`sent_at ?? received_at ?? now()`. And `mo_media` (MMS) exists in the
model but Danish carriers strip media long before it reaches the provider,
so the media path stays exercised only through `devtools/` — unchanged from
what `docs/email-attachments-plan.md` already says.

**Delivery reports.** With `per_recipient_final`:

```
type                      recipient_delivery_report_sms
batch_id, client_reference
recipient                 the number
status                    Queued|Dispatched|Delivered|Failed|Expired|Rejected|Aborted|Cancelled|Deleted|Unknown
code                      detailed numeric code (SMPP-derived)
at, operator_status_at    timestamps
encoding                  GSM|UNICODE, if smart encoding is on
number_of_message_parts   only when max_number_of_message_parts was set
```

`status` is the simplified state the UI needs; `code` is the detail worth
logging; `number_of_message_parts` × `encoding` is the billing unit.

**Callback authenticity — the one real gap, and it is not like Twilio.**
Twilio signs the URL it dialled, which is why `INBOX_SMS_WEBHOOK_URL` exists.
Sinch does not. What the documentation offers for SMS callbacks is **Basic
authentication or OAuth 2.0 on the callback URL**, plus custom headers an
account manager can configure. Separately, the official SDKs ship an HMAC
verifier for the SMS callback processor, identical to the Conversation API's
scheme:

```
signedData = body + "." + nonce + "." + timestamp
signature  = base64( HMAC-SHA256( secret, signedData ) )
headers    x-sinch-webhook-signature
           x-sinch-webhook-signature-nonce
           x-sinch-webhook-signature-timestamp
```

(The Numbers API uses a third, weaker scheme — `x-sinch-signature` =
hex HMAC-SHA1 of the raw body. Not relevant unless we automate provisioning.)

So `VerifySinchSignature` should be built to accept **whichever of the two we
are actually given**, and fail closed when neither is configured — the
posture `VerifyTwilioSignature` took, and for the same reason: an unverified
public endpoint that writes into a firm's inbox is worse than a broken one.
Order of preference:

1. HMAC, if the service plan exposes a callback signing secret. Verify on
   the **raw body before JSON parsing**, and reject a timestamp outside a
   few minutes' window, because the signature is replayable without it.
2. Basic auth credentials in the callback URL, compared with
   `hash_equals`, plus a secret path segment on the route so the URL is not
   guessable — the shape `INBOX_EMAIL_WEBHOOK_TOKEN` was already reserved
   for.

Confirming which of these an SMS service plan actually offers is open
question 3, and it is worth pushing for the HMAC: basic auth over TLS is
fine but it is a shared secret in a URL, and it gives no replay protection
at all.

**Rate limits.** Per service plan, in messages per second, set at onboarding;
a batch of 10 recipients counts as 10. Ceiling of 700 requests/second per IP.
At our volumes this is not a constraint, but it is one more argument against
a service plan per firm (decision below): n plans means n small limits
instead of one big one.

## What Mailgun actually gives us

**Regions.** `api.eu.mailgun.net`, `smtp.eu.mailgun.org`, MX
`mxa.eu.mailgun.org` / `mxb.eu.mailgun.org`. Data never leaves the region it
is processed in, and EU domains sit under the same account and billing plan
as US ones — no separate account needed, unlike Sinch's region split.

**Domains.** One sending domain per firm (decision 5), each with its own
SPF/DKIM records the firm adds to DNS. `GET /v4/domains/{domain}` returns the
domain's state and its required records — which is exactly what the
unimplemented `app:verify-email-dns` needs, and why that command stops being
provider-independent guesswork. Verified there maps onto
`corporation_addresses.verified_at`, which `ChannelAvailability` already
requires before it will call an email channel `active`.

**Inbound.** A route is a filter plus actions; `catch_all()` matches anything
arriving for a domain we own, and `forward("https://…")` + `stop()` posts a
parsed copy to us. Fields, as
`application/x-www-form-urlencoded` — or `multipart/form-data` when there
are attachments:

```
signature, timestamp, token                 authenticity
recipient, sender, from, subject            addressing
body-plain, body-html                       the message
stripped-text, stripped-html,
  stripped-signature                        quoted-reply and signature removed
message-headers                             every MIME header, JSON-encoded
attachment-count, attachment-1…N            the files themselves, as parts
content-id-map                              inline images → their parts
```

Three things follow. `message-headers` is where `Message-Id`, `In-Reply-To`
and `References` live — they are not discrete fields, so the controller
parses that JSON and lifts the three the adapter wants. `stripped-text` is a
genuine gift for an inbox: it is the reply without the quoted chain
underneath, which is what a person actually wrote; store it as `body` and
keep the full `body-plain`/`body-html` for the rich view. And **attachments
arrive as file parts on the request**, so the email side never needs the
"fetch the bytes back from the provider with the provider's credentials"
dance that `docs/email-attachments-plan.md` item 1 describes for Twilio —
that problem shrinks to the SMS/MMS side only.

**Authenticity.** `hex( HMAC-SHA256( signing_key, timestamp . token ) )`,
compared with `hash_equals`. The key is the **HTTP webhook signing key**,
which is a different credential from the API key — a well-known trap, and
worth a comment in the middleware. The signature is identical on retries, so
replay protection is on us: reject a `timestamp` older than a few minutes,
and store `token` briefly (cache, TTL a few minutes) to reject a repeat.

**Retries.** 10m, 15m, 30m, 1h, 2h, 4h, over eight hours. A `406` stops them.
This maps cleanly onto the module-swallow rule from `docs/email-plan.md`
decision 4: a firm switched off for email returns 200 and drops the mail
silently, and only a genuinely malformed payload gets the code that stops
retries.

**Sending.** `POST /v3/{domain}/messages` with `from`, `to`, `subject`,
`text`, `html`, `h:Message-Id`, `h:In-Reply-To`, `h:References`, and
`attachment` file parts. Two settings we must set deliberately:

- **`o:tracking: no`.** Mailgun's open and click tracking rewrites every
  link through a tracking domain and adds a pixel. On a one-to-one reply
  from a plumber that is both weird — the customer sees mangled URLs — and
  an ePrivacy consent problem we have no basis for. Off, per message and
  per domain.
- **Suppression lists.** Mailgun keeps bounce, unsubscribe and complaint
  lists per domain and **silently drops** sends to addresses on them. A
  firm's reply vanishing with no error is exactly the failure mode
  decision 7 exists to prevent, so suppression has to become visible:
  check it on send failure, and give ops a way to clear an entry. This is
  the email half of slice 5.

**Plans.** Free / Basic $15 (5 routes) / Foundation $35 / Scale $90.
Subaccounts require Scale — which matters for the section below.

## Grouping usage per firm

The question this plan exists to answer. There are three places grouping can
live, and they are not alternatives — the first is mandatory, the other two
are optional reinforcement.

### 1. Our own database is the billing record

Every message already carries `corporation_id`. A per-firm usage figure is a
`GROUP BY corporation_id, channel` over `messages` for a period, and it is
the only figure we can put on an invoice to the firm, because it is the only
one we control end to end.

What is missing from it today is **the billed unit**. An SMS is billed per
segment, not per message: 160 characters in GSM-7, 70 in UCS-2, and a single
Danish "å" in an otherwise plain text silently halves the limit. A 200-
character reply can therefore be two segments or four, and `messages` records
none of that. So the grouping work is really recording work:

- `number_of_message_parts` and `encoding` from the delivery report (which
  is why `max_number_of_message_parts` is always set on send).
- the final `status` and `code`, so we can decide whether an undelivered
  message is billable — and so the firm can see it (decision 7).
- for email, one message is one unit; the interesting number is per-domain
  volume, which we already have.

### 2. `client_reference` on every SMS batch

A stable, opaque per-corporation key — `corp-{id}`, no PII — set on every
batch. Sinch echoes it back in every delivery report, and it is filterable in
Sinch's own reporting. It buys nothing we do not already know from
`corporation_id`; what it buys is **reconciliation**: when Sinch's invoice
and our metering disagree, this is the join column that finds out where. Free
to set, impossible to backfill.

### 3. Provider-side cost centres — and why not, for now

Both providers have a real per-customer construct:

- **Sinch subprojects** are explicitly the reseller model: one subproject
  per end customer, usage measured separately, its own API access key.
- **Mailgun subaccounts** give separate sending domains, IPs, API keys and
  users, with usage reported per subaccount.

**Recommendation: one Sinch project with one service plan, and one Mailgun
account, for every firm.** Four reasons:

1. **Neither gives separate invoicing.** Sinch subprojects cannot have
   their own billing account — it stays with the parent project. Mailgun
   subaccount usage rolls into the primary account. So both are cost
   *reporting*, and we are already building better cost reporting than
   either, in layer 1.
2. **The ops cost is per firm and never ends.** A Sinch subproject does not
   get a service plan automatically — that is a manual step, and each one
   then needs its own API token, its own callback URL configuration and its
   own rate limit. For a customer base of 10–20-person trade firms, that is
   a provisioning checklist that grows linearly and breaks quietly.
3. **Mailgun subaccounts cost $90/month** (Scale plan) to unlock, for a
   separation we get for free: one sending domain per firm already makes
   Mailgun's own logs and analytics filterable per firm, because the domain
   *is* the firm.
4. **Shared sending reputation is the right default at this volume.** Per-firm
   IP isolation only helps a sender with enough consistent volume to warm a
   dedicated IP. A tradesman replying to customers has nothing like that
   volume, and an isolated cold IP would deliver *worse*, not better.

Revisit when one of these becomes true: a firm demands its own dedicated IP
or its own provider contract; a firm's volume is large enough that its
deliverability affects others; or we grow to a scale where Sinch's per-firm
reporting matters more than our own metering. None of those are near.

### What this means concretely

A firm's identity at the providers is **its own addresses** — one Danish
number in `corporation_addresses`, one mail subdomain in the same table —
which is exactly the structure slice 1 of `docs/email-plan.md` already built.
Nothing new is needed at the provider to tell firms apart. Inbound routing
resolves the corporation from the number or mailbox the message was sent to,
on both channels, with no provider-side tenancy involved at all.

## Data model changes

```
messages         + delivery_status  nullable string   (queued|sent|delivered|
                                                       failed|expired|unknown)
                 + delivered_at     nullable datetime
                 + segments         nullable smallint (SMS parts; 1 for email)
                 Channel-neutral on purpose: "did this arrive" is a question
                 every channel answers, and the provider's own vocabulary
                 stays in channel_data. Nullable throughout — not to
                 accommodate history (there is none) but because an outbound
                 message genuinely has no delivery status until its report
                 arrives, and "unknown" is a real state to be able to show.

                 ⚠️ messages is not on the partial-index list, but check
                 before writing the migration (CLAUDE.md's SQLite trap).

channel_data     no schema change. Sinch: batch_id replaces message_sid;
                 delivery code, encoding and operator_id land here.
                 Mailgun: the message id it returns, plus the route token.

corporations     no change. client_reference is derived (`corp-{id}`), not
                 stored — a stored copy is one more thing to drift.

corporation_addresses
                 no change. verified_at gains a real writer for email
                 (app:verify-email-dns reading Mailgun's domain state)
                 instead of only the manual --verified stamp.
```

## Working against the real providers, safely

Everything below slice 1 eventually has to be proved against the real thing —
a simulated payload cannot tell us whether our signature check matches
Sinch's, or whether Mailgun's `message-headers` parse the way we assumed. But
"real provider" and "real recipient" are two different questions, and only
the first one has to be answered locally. Three rungs, climbed in order.

### Rung 1 — no provider at all (the default, and it stays the default)

`SMS_TRANSPORT=log`, `EMAIL_TRANSPORT=log` or `mail` into Mailpit, and the
`_dev/inbound-sms` / `_dev/inbound-email` simulator from `docs/email-plan.md`
slice 6. This is where day-to-day work happens and where it should stay:
nothing leaves the building, no credentials exist, no bill accrues. It proves
everything downstream of the adapter, which is most of the system.

What it cannot prove: the provider's actual wire format, its signature
scheme, our credentials, and the region.

### Rung 2 — real credentials, nothing delivered

Both providers have a first-class way to be called for real without anything
reaching a person. This is the rung that does most of the work.

**Sinch: `POST …/batches/dry_run`.** Same request body as a real batch;
nothing is sent and nothing is billed. It answers back:

```
number_of_recipients
number_of_messages                       total parts across the batch
per_recipient[{ recipient, number_of_parts, body, encoding }]
```

That exercises the credentials, the service plan, the EU base URL, our
request shape and our error handling — and it hands back exactly the
`number_of_parts` / `encoding` pair that slice 5's metering depends on. So
the segment-counting maths of slice 6 can be built and checked in full
without one real text being sent. Worth wiring as an artisan command
(`app:sms-dry-run`) rather than a one-off curl, because it is also the right
tool for answering "why was that message three segments?" in support.

**Mailgun: the sandbox domain plus `o:testmode`.** Every account is
auto-provisioned a `sandbox….mailgun.org` domain that needs no DNS at all —
it can send (only to authorized recipients) and it can receive (limited to
one route). `o:testmode: yes` on a send makes Mailgun accept and log the
message without delivering it. Two caveats worth knowing before they
surprise someone: authorized-recipient verification is still required even
in test mode, and **testmode sends still consume credits**.

### Rung 3 — real delivery, to us and only us

The last mile: one text to a phone we own, one mail to a mailbox we own.

- One test number, and Mailgun's authorized recipients (five, maximum).
- Inbound needs a public URL, so a tunnel — `cloudflared tunnel` or `ngrok`
  pointed at `api-dev` on 8080. Both webhook routes carry a secret path
  segment and a fail-closed signature middleware, which is what makes a
  temporarily public dev stack tolerable; the tunnel still comes down when
  the session ends.
- **Capture, then stop tunnelling.** The point of rung 3 is to obtain one
  genuine Sinch MO callback and one genuine Mailgun route POST — headers and
  raw body both. Save them as test fixtures. From then on the payload shape
  and the signature verification are covered by `make unit` permanently, and
  the tunnel goes back in the drawer instead of becoming part of the loop.

### The guardrails, none of which are optional

1. **The `.env` pin must grow to cover the new variables.** `CLAUDE.md`
   already records why `phpunit.xml` and the test Compose stack pin
   `SMS_TRANSPORT=log` and blank Twilio vars: `server/.env` is read in both,
   so without the pin a developer's real credentials would be live during
   tests. The moment `SINCH_*` and `MAILGUN_*` exist, they join that pin —
   including `EMAIL_TRANSPORT=log`. This is the single highest-consequence
   line in this whole section: it is the difference between a test run and
   a test run that texts a seeded customer's number.
2. **A recipient allowlist in both transports, active outside production.**
   When `APP_ENV !== 'production'`, refuse any recipient absent from
   `INBOX_DEV_ALLOWED_RECIPIENTS` — loudly, as an exception, never silently
   dropped. The transport pin is the brace; this is the belt, and it is the
   one that catches the real accident: somebody setting `SMS_TRANSPORT=sinch`
   in dev against a database full of seeded numbers.
3. **Dev gets its own tenancy at both providers.** A Sinch **subproject**
   with its own service plan and API token, and Mailgun's sandbox domain.
   The grouping section argues against subprojects per *customer*; this is
   the one place the construct genuinely earns its keep, and for a different
   reason — a dev credential must not be physically able to send from a
   customer's number or domain. It also solves the callback problem: Sinch's
   inbound callback URL is configured **per service plan**, so pointing dev
   at a tunnel is impossible without a separate plan unless you are willing
   to repoint production. You are not.
4. **Mailgun route ordering.** Routes are account-wide, and the production
   route is a `catch_all()`. The dev route must therefore sit at a *higher*
   priority (lower number) with an explicit
   `match_recipient(".*@sandbox….mailgun.org")` and a `stop()`, or the
   catch-all swallows it first.
5. **Dev traffic is labelled.** `client_reference` becomes
   `dev-corp-{id}` outside production, so anything that does reach Sinch's
   reports is identifiable at a glance rather than quietly inflating a
   firm's usage figures.

## Slices

### Slice 1 — Delete Twilio, make the SMS adapter provider-neutral

Goal: no provider at all. With nothing live (see *Cutover*), Twilio is not a
thing to migrate off carefully — it is dead code, and dead code left standing
during a swap is what makes the swap ambiguous.

**There is no inbound SMS webhook between this slice and slice 3**, and it
costs less than it sounds. `_test/inbound-sms` keeps the whole ingest
pipeline under test, so the suite stays green and Playwright still exercises
the inbox end to end; `_dev/inbound-sms` and `devtools/` — already built,
despite `docs/email-plan.md` slice 6 still showing unticked — keep a
developer able to fake an inbound text with pictures throughout. What is
genuinely absent is a route a real provider could call, which is precisely
what slice 3 is.

- [x] Delete `TwilioSmsTransport`, `TwilioWebhookController`,
      `VerifyTwilioSignature`, the `services.twilio` block, the `TWILIO_*`
      and `INBOX_SMS_WEBHOOK_URL` env entries, and `composer remove
      twilio/sdk`. `SMS_TRANSPORT` is left with `log` alone until slice 2.
- [x] `SmsChannelAdapter::receive()` takes flat neutral keys
      (`from`/`to`/`body`/`sent_at`/`media[]`) instead of Twilio's
      `From`/`To`/`Body`/`NumMedia`/`MediaUrl{i}`. The MMS-numbering loop
      goes with the controller; the neutral shape is what slice 3's
      controller will translate *into*. Done, and `channel_data`'s
      `message_sid` key went with it — SID is a Twilio word — so both
      directions now write `provider_id`. `_dev/outbound` and `devtools/`
      follow it.
- [x] `_test/inbound-sms` posts neutral keys (it currently constructs a
      Twilio payload, which is the tell that the seam was in the wrong
      place).
- [x] **`IngestInboundMessage::storeAttachments()` loses its credentials.**
      It fetches inbound media with `config('services.twilio.sid')` /
      `.token` — a provider credential in the core, and the config block it
      reads is being deleted in this same slice. Drop the basic auth and
      leave the fetch unauthenticated, with a comment pointing at
      `docs/email-attachments-plan.md` item 1, which owns moving the fetch
      behind the adapter properly. Deliberately the cheap fix: Mailgun hands
      attachments over as request parts and never needs a fetch at all,
      Danish carriers strip MMS media long before it reaches a provider, and
      there is no live data to lose if a future provider turns out to want
      auth — it will fail loudly the first time somebody exercises it.
      Done as described; the "fetched and kept" test now asserts the request
      carries *no* `Authorization` header, so the removal is pinned rather
      than merely performed.
- [x] Verify: `make unit` + `make test` green. Behaviour changes in exactly
      one way — there is no live SMS webhook — and nothing else moves.

### Slice 2 — Sinch SMS transport (outbound) — built, then removed 2026-12-09

Goal: texts leave through Sinch. Inbound arrives nowhere until slice 3, so
this half is proved on its own — the dry-run command below is what proves it
without sending anything.

**Two prerequisites, both sales-gated, both worth raising in one email:**
the Sinch account sitting in the EU region (decision 1), and **an actual
Danish number to send from** (open question 1 — none are showing as
available self-serve). The code can be written against
`eu.sms.api.sinch.com` before either lands, but the manual verification at
the end of this slice cannot pass without both, and a US service plan
quietly working is exactly the outcome to avoid.

- [ ] `SinchSmsTransport implements SmsTransport`, plain `Http`, posting a
      `mt_text` batch: `to`, `from`, `body`, `client_reference`
      (`corp-{id}`), `delivery_report: per_recipient_final`,
      `max_number_of_message_parts`, `expire_at`. Returns the batch id.

      **`SmsTransport::send()` now takes an `OutboundSms` value object**
      rather than three strings. It had to grow to carry `client_reference`,
      and `EmailTransport::send(OutboundEmail)` was already the house shape;
      the next thing a provider wants — an idempotency key, a validity
      window — is now a property rather than a change to every transport's
      signature.

      Two values the plan left open, both settled as config with defaults so
      they can be argued with in an env file rather than a diff:
      `INBOX_SMS_TTL_HOURS` = 24 (Sinch defaults to its three-day maximum,
      which is far too long — "we are coming Tuesday" delivered Thursday is
      worse than never, because the firm believes it was read), and
      `INBOX_SMS_MAX_MESSAGE_PARTS` = 25. The second is not a limit: the
      delivery report omits the part count unless the field is present, and
      the value must sit *above* anything `maxBodyLength` can produce — 1600
      characters is 24 parts once one Danish "a-ring" drops a concatenated
      part to 67 characters — or Sinch would refuse a message our own
      validation passed.
- [ ] A provider refusal raises `ValidationException` on the `body` key with
      Sinch's own reason passed through, keeping the `inbox.sms_refused`
      wording the deleted Twilio transport established — the refusal names
      the number, the region or the account, and that is the sender's to
      read rather than ours to flatten into "something went wrong".
- [ ] `services.sinch` config block: `service_plan_id`, `api_token`,
      `region` (default `eu`), `callback_secret`. `SMS_TRANSPORT=sinch`
      alongside `log`; `.env.example` documented.
- [ ] Guardrails, in the same commit as the credentials that make them
      necessary: `SINCH_*` added to the `phpunit.xml` and test-stack pin
      beside `SMS_TRANSPORT=log`, and the non-production recipient allowlist
      in the transport. See *Working against the real providers, safely*.
      The allowlist is `INBOX_SMS_DEV_ALLOWED_RECIPIENTS` and **fails
      closed** — empty means no real text may be sent at all. The accident
      being prevented is `SMS_TRANSPORT=sinch` in development against a
      database full of seeded numbers, and a permissive default would
      prevent nothing. Entries are normalized, so a number written the way a
      human writes it still matches.
- [ ] `app:sms-dry-run`: posts to `…/batches/dry_run` and prints the
      per-recipient part count and encoding. Proves credentials, region and
      request shape without sending, and doubles as the support tool for
      "why was that three segments?".
- [ ] PHPUnit against a faked `Http`: request shape, `client_reference`,
      batch id into `channel_data`, refusal → validation error.
- [ ] Sinch rejects a `from` that is not provisioned on the service plan, and
      `app:attach-address` records numbers without asking the provider
      anything — so a typo becomes a runtime send failure for one firm, found
      by a customer. Make the dry-run command usable as that check
      (it sends nothing and still proves the number), and put it in slice 7's
      runbook immediately after the attach step.
- [ ] Verify: 305 tests pass. **The manual send from a real service plan to
      one real phone is still outstanding** — it needs the EU account from
      this slice's prerequisite, and `app:sms-dry-run` is what to run first
      when it arrives, because it proves credentials, region and the firm's
      own number without sending anything.

### Slice 3 — Sinch inbound webhook

Goal: customers' texts arrive through Sinch.

- [ ] `VerifySinchSignature`: HMAC over the raw body if a callback secret
      is configured, otherwise basic-auth comparison with `hash_equals`;
      fail closed when neither is configured. Timestamp window on the HMAC
      path. Route carries a secret path segment either way.
- [ ] `SinchSmsWebhookController`: renames Sinch's fields into the neutral
      shape from slice 1, resolves the corporation from `to` against
      `corporation_addresses` (any address of the kind, not just the
      primary — the existing rule), keeps the module swallow, returns
      **plain 200 JSON** rather than TwiML.
- [ ] `sent_at ?? received_at ?? now()` for the message timestamp — a real
      gain over Twilio, which sends no send time.
- [ ] Dedupe on Sinch's MO `id`: a redelivered callback must not file the
      text twice. (Twilio never forced this; a JSON callback with retries
      does.)
- [ ] PHPUnit: signature fail-closed, replay rejected, unknown `to` → 404,
      module off → swallow, `mo_text` end to end.
- [ ] Verify: `make unit` + `make test`; manual text from a real phone into
      a real inbox.

### Slice 4 — Mailgun: outbound, inbound, DNS verification

**Built 2026-12-15, except the last two items** — see `docs/email-plan.md`
slice 4 for what landed. Changes from the list below: the firm forwards its
own mailbox rather than moving a subdomain's MX (decision 5 is superseded),
`app:verify-email-dns` became `app:verify-email-address` (domain *and*
forwarding round trip), and inbound attachments stay with
`docs/email-attachments-plan.md`. The Mailgun console set-up (catch-all
route, ingest domain) and the manual round trip need a real account.

Goal: the three provider-shaped holes left open in `docs/email-plan.md`
slice 4 are filled and email works against real mail.

- [ ] `MailgunEmailTransport implements EmailTransport`: `POST
      {api_base}/v3/{domain}/messages`, domain taken from the sending
      address, `h:Message-Id`/`h:In-Reply-To`/`h:References` from
      `OutboundEmail`, `o:tracking: no`. Returns our own `Message-ID` as
      today, so threading is unchanged. `EMAIL_TRANSPORT=mailgun` alongside
      `log` and `mail`; `mail` stays, because Mailpit is still how dev sees
      outbound.
- [ ] `VerifyMailgunSignature`: `hex(HMAC-SHA256(signing_key,
      timestamp.token))`, `hash_equals`, timestamp window, `token` cached
      briefly for replay rejection. Comment naming the signing-key-vs-API-key
      trap.
- [ ] `MailgunInboundController`: parses `message-headers` for `Message-Id`
      / `In-Reply-To` / `References`, prefers `stripped-text` for `body`,
      keeps `body-html` for the rich view, resolves the corporation from
      `recipient`, hands the neutral payload to `EmailChannelAdapter::receive()`
      untouched. Module off → 200 and silence; malformed → 406 so retries
      stop.

      **`stripped-text` is a heuristic, so keep `body-plain` as well.**
      Stripping the quoted chain is right for an inbox — it is what the
      person actually wrote — but a wrong strip silently deletes words from
      the searchable body, and `body` is the canonical plain form on every
      channel. Store the unstripped `body-plain` in `channel_data` and fall
      back to it when `stripped-text` is empty. Cheap now, unrecoverable
      later.
- [ ] `app:verify-email-dns`: reads `GET /v4/domains/{domain}`, prints the
      records the firm still has to add, and stamps
      `corporation_addresses.verified_at` when Mailgun says the domain is
      active. This is what `--verified` was standing in for.
- [ ] One `catch_all()` route in Mailgun forwarding to the webhook —
      configured once, by hand, not per firm. A dev route on the sandbox
      domain sits above it with `stop()`, or the catch-all swallows dev mail
      first.
- [ ] Guardrails, same commit as the credentials: `MAILGUN_*` and
      `EMAIL_TRANSPORT=log` pinned in `phpunit.xml` and the test stack, and
      the non-production recipient allowlist in the transport.
- [ ] PHPUnit: signature fail-closed and replay, header parsing incl. a
      mid-chain `In-Reply-To`, `stripped-text` preferred, unknown recipient,
      module swallow, attachments as multipart parts.
- [ ] Verify: `make unit` + `make test`; manual round trip from a real
      mailbox to a real firm subdomain and back.

### Slice 5 — Delivery outcome

Goal: a message that did not arrive says so, on both channels
(decision 7).

- [ ] Migration: `messages.delivery_status`, `delivered_at`, `segments`.
- [ ] `SinchDeliveryReportController` on the same signed route family:
      matches `batch_id` in `channel_data`, writes status, code, encoding
      and `number_of_message_parts`.
- [ ] Mailgun delivery webhooks (`delivered`, `permanent_fail`,
      `temporary_fail`, `complained`) onto the same columns, matched by the
      Mailgun id in `channel_data`. *Partly there (2026-12-15):*
      `MailgunEventController` already takes permanent failures and
      rejections, matched by our Message-ID, into `RecordDeliveryFailure`
      — a line in the conversation and `message.delivery_failed` on the
      spine, already in `BroadcastInboxUpdate::TYPES`. What is left here is
      the columns, the other event types and the mark on the message.
- [ ] Suppression made visible: a send refused because the address is on a
      bounce/complaint list becomes a named failure, not silence, and ops
      gets a way to clear one.
- [ ] The status change has to reach an open browser. Delivery callbacks
      arrive minutes after the send, long after the request that created the
      message returned, so record a `message.delivery_failed` entry on the
      event spine and add it to `BroadcastInboxUpdate::TYPES` — that listener
      already turns a spine entry into an `InboxUpdated` push and needs no
      other change. Failures only: a broadcast per successful delivery would
      be one push per text carrying no news.
- [ ] `web/`: a failed outbound message is marked in the timeline. Nothing
      elaborate — the absence of a mark is the current bug.
- [ ] `_test` endpoints to drive both callbacks; Playwright asserting the
      failed state renders.
- [ ] Verify: `make unit` + `make test`.

### Slice 6 — Per-firm usage

Goal: the numbers behind an invoice, read from our own data.

- [ ] A usage read: per corporation, per channel, per month — message
      count, segment count, delivered vs failed. An artisan command is
      enough; **no billing, no pricing, no UI** until asked.
- [ ] Reconciliation note in the runbook: how to line our figures up
      against Sinch's `client_reference` report and Mailgun's per-domain
      analytics, and what a mismatch usually means.
- [ ] Verify: `make unit`.

### Slice 7 — Runbook and documentation

The deletion moved to slice 1, so what is left here is the writing — which is
still real work, and still the difference between a plan and a product
somebody else can operate.

- [ ] Onboarding runbook: buy the DK number → `app:attach-address` →
      `app:enable-module sms` → firm creates the mail subdomain → the exact
      DNS records → `app:verify-email-dns` → `app:enable-module email`.
      **With decision 5's subdomain warning in capitals.**
- [ ] Update `CLAUDE.md` (the SMS-specifics paragraph names Twilio
      throughout), `docs/product.md`'s current-state section, and
      `docs/email-plan.md` open question 1 → resolved. In `docs/product.md`,
      **delete "keeping the firm's existing phone number" from the "later,
      deliberately not now" list** rather than moving it — per decision 8 it
      is not later, it is not happening. Number port-in also stops being a
      supplier-selection criterion in `docs/email-plan.md`'s open question 1,
      for the same reason: if every firm gets a new number, there is never
      anything to port.
- [ ] Verify: `make unit` + `make test`.

## Cutover

**There isn't one, and that is a decision worth writing down rather than
leaving as a happy accident.** Nothing is live: no firm is on a Twilio
number, and the database holds only development and test data, all of it
disposable. So there is no migration, no parallel running, no grace period,
and no port.

Three consequences, each of which removes work from this plan:

- **Twilio dies in slice 1, not slice 7.** With nothing to migrate off, it is
  dead code, and carrying it through six slices as a fallback would make
  every one of them ambiguous about which provider is really in play. The
  deletion leads instead of trailing.
- **No migration accommodates history.** New columns are shaped by what the
  domain actually needs, not by what old rows would claim; backfills are
  unnecessary; and any migration in this plan may be developed by resetting
  and re-seeding rather than by writing a careful data step. The one thing
  that does *not* relax is `CLAUDE.md`'s partial-index trap — that is about
  SQLite rebuilding a table, not about the data in it, and it bites just as
  hard on an empty table.
- **Number porting stops mattering.** It was a hard supplier-selection
  criterion in `docs/email-plan.md`'s open question 1, on the strength of
  `docs/product.md`'s "keep the firm's existing phone number". Decision 8
  removed that goal; having no incumbent numbers removes the last reason to
  care. Sinch's DK port-in process no longer needs confirming before we
  commit.

**What does need doing, once:** the developer setup in `server/.env` moves
over — a Sinch number in place of the Twilio one, and the `cloudflared`
tunnel URL repointed from the Twilio webhook route to the Sinch one in
slice 3. That is the whole of it.

One thing to fix while passing, because it is the state of the working tree
rather than a hypothetical: `server/.env` currently holds real Twilio
credentials alongside `SMS_TRANSPORT=log`. That is exactly the arrangement
the `phpunit.xml` and test-stack pin exists to make safe, and it is why the
guardrail bullets sit inside slices 2 and 4 rather than in the runbook. When
those credentials are deleted in slice 1, the `SINCH_*` ones that replace
them arrive already pinned.

**If this assumption ever stops holding** — a firm goes live on Twilio before
slice 1 lands — stop and re-plan. The data model would support running both
providers side by side for inbound (several addresses per corporation,
`is_primary` governing only where new exchanges start), but outbound would
not, because `SmsTransport` is a single container binding chosen by one
config value. That is a slice nobody should write speculatively.

## What this plan does not cover

Named so they are decisions rather than discoveries.

- **The `_dev` inbound simulator** is already built — `server/routes/dev.php`
  and `devtools/`, both carrying SMS and email, with a file picker for fake
  MMS. `docs/email-plan.md` slice 6 still shows its boxes unticked, which is
  a bookkeeping error in that document rather than missing work; correct it
  there when slice 7 sweeps the docs. Rung 1 of the testing section is
  therefore fully available today.
- **Queued outbound and the send-side dedupe guard.** Sending stays
  synchronous, exactly as it is today; `docs/email-attachments-plan.md`
  slice 5 owns the move to a queue, and decision 9's idempotency guard lands
  with it there, not here.
- **Outbound attachments.** Mailgun's messages endpoint takes `attachment`
  file parts, so `MailgunEmailTransport` is the right place for it and will
  be ready — but the feature belongs to `docs/email-attachments-plan.md`.
- **Voice.** Out of scope, and now out permanently rather than by choice.
  Sinch's own DK capability matrix marks **"Voice + Messaging" unavailable
  on every Danish number type** — local, national, mobile, toll-free, all of
  them. Calling exists (inbound on national/mobile/toll-free, outbound on
  national/mobile) and messaging exists everywhere, but *not on the same
  number*. So the earlier advice here — buy a voice-capable number now
  because an SMS-only one cannot be upgraded later — was wrong for Denmark:
  there is nothing to buy. If voice is ever wanted alongside the inbox, it
  is a second number, or a second provider, and it is a product decision
  rather than a purchasing one.

## Open questions

1. ~~**Can Sinch actually supply a Danish number?**~~ — **ANSWERED, no.**
   Settled empirically on 2026-08-28 against Sinch's own Numbers API
   (`GET /v1/projects/{id}/availableNumbers`), not from a marketing page:

   | Query | Result |
   |---|---|
   | DK MOBILE, `capabilities=SMS` | **0 numbers** |
   | DK MOBILE, `capabilities=VOICE` | 10 numbers, capability `VOICE` only |
   | DK MOBILE, no filter | 10 numbers, capability `VOICE` only |
   | DK LOCAL / TOLL_FREE | none at all |
   | SE MOBILE, `capabilities=SMS` (control) | 25 numbers, capability `SMS` |
   | GB MOBILE, `capabilities=SMS` (control) | 25 numbers, incl. **`SMS+VOICE`** |

   Three things follow, and together they close the question:

   - **This is not a stock problem.** Danish numbers are in inventory and
     buyable today at EUR 7 setup + EUR 7/month, with no supporting
     documentation flagged. They are simply voice-only. There is no DK
     SMS number product at Sinch to be out of stock of.
   - **The controls prove the API and the filter work.** Sweden returns
     SMS-capable mobiles; Great Britain returns numbers whose capability set
     is literally `SMS+VOICE`. So dual-capability numbers are a real Sinch
     product — Denmark is a coverage gap, not a product gap.
   - **It confirms the DK capability matrix was accurate**, which is worth
     remembering next time: on this one Sinch's published table told the
     truth, while DIDWW's page header did not.

   Reproduce with `scratchpad/sinch-numbers.py`. An account manager can
   still be asked to open DK dual-capability coverage — GB shows the product
   exists — but that is a roadmap request with no timeline, not a
   provisioning step, and nothing should be planned around it.

2. **Which callback authentication an SMS service plan actually offers.**
   The documentation says basic auth or OAuth 2.0; the official SDKs ship
   an HMAC verifier. Push for the HMAC — basic auth is a shared secret in a
   URL with no replay protection. `VerifySinchSignature` is designed to
   take either, so this shapes the middleware but does not block slice 3.
3. **DK rate card and joint invoicing.** Prior research (2026-08) put Sinch
   DK at $0.0431 outbound with free inbound against Twilio's $0.0592 +
   $0.0075, but that is list pricing, not a quote. Still needed: the DK
   rate at our expected volume, monthly number rental, and whether Sinch
   SMS and Mailgun can land on one invoice or are separately contracted and
   billed. The last one does not change any code — it changes whether "one
   supplier" was ever true.
4. **Retention and erasure at the providers.** `Customer` erasure scrubs
   our copy and soft-deletes identities, but Sinch retains message records
   and Mailgun stores inbound messages and logs for a retention window.
   A firm's DPA obligations do not stop at our database. Needed: each
   provider's retention period, whether it is configurable, and whether
   erasure should call out to them. Not blocking, but it is a promise we
   are implicitly making the moment we sign a customer.
5. **What "STOP" means here.** Sinch supports opt-out keywords, and the SMS
   API has keyword management. Danish law does not require opt-out on
   transactional service messages — "your plumber arrives Tuesday" is not
   marketing — but a customer who texts STOP has said something, and it
   currently lands in the inbox as an ordinary message with no special
   meaning. Probably correct for now; worth a deliberate decision rather
   than an accident.

## Sources

Sinch SMS API [getting started](https://developers.sinch.com/docs/sms/getting-started) ·
[API reference](https://developers.sinch.com/docs/sms/api-reference) ·
[inbound messages](https://developers.sinch.com/docs/sms/common-operations/inbounds) ·
[rate limits](https://developers.sinch.com/docs/sms/resources/message-info/rate-limits) ·
[subprojects](https://developers.sinch.com/docs/subproject/overview/) ·
[imported and hosted numbers](https://developers.sinch.com/docs/numbers/api-reference/imported-numbers-overview) ·
[Numbers API](https://developers.sinch.com/docs/numbers/getting-started).
Payload shapes cross-checked against [`sinch/sinch-sdk-node`](https://github.com/sinch/sinch-sdk-node)
(`packages/sms/src/models/v1/*`, `packages/sdk-client/src/utils/authorization.helper.ts`).
Sinch community: [callback URLs per service plan](https://community.sinch.com/t5/SMS/How-do-I-assign-a-callback-URL-to-an-SMS-service/ta-p/8414) ·
[hosted messaging is US/Canada only](https://community.sinch.com/t5/Virtual-Numbers/Hosted-Messaging-for-US-and-Canada-Numbers/ta-p/11649) ·
[porting, hosting and importing](https://community.sinch.com/t5/Virtual-Numbers/Porting-Hosting-and-Importing-Numbers-with-Sinch/ta-p/12388).
Mailgun [route actions and forward fields](https://documentation.mailgun.com/docs/mailgun/user-manual/receive-forward-store/receive-http) ·
[routes](https://documentation.mailgun.com/docs/mailgun/user-manual/receive-forward-store/routes/) ·
[securing webhooks](https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/securing-webhooks) ·
[messages API](https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/messages) ·
[subaccounts](https://documentation.mailgun.com/docs/mailgun/user-manual/subaccounts/subaccounts) ·
[regions](https://www.mailgun.com/about/regions/).
Safe local testing: Sinch dry-run request/response shapes from the Node SDK
(`packages/sms/src/models/v1/dry-run-*`); Mailgun
[sandbox domains](https://documentation.mailgun.com/docs/mailgun/user-manual/domains/domains-sandbox) ·
[test mode](https://documentation.mailgun.com/docs/mailgun/user-manual/sending-messages/test-mode) ·
[authorized recipients](https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/account-management/post-v5-sandbox-auth_recipients).
Danish SMS sender-ID registration is [optional, not mandatory](https://commsrisk.com/denmark-to-introduce-sms-senderid-registration-to-counter-smishing/),
and irrelevant while we send from real numbers rather than alphanumeric sender IDs.
