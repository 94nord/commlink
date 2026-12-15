<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default phone region
    |--------------------------------------------------------------------------
    |
    | Region used to interpret local-format phone numbers (a bare Danish
    | "12345678") when normalizing them to E.164. Numbers that already carry
    | a country code are unaffected. Set per deployment — never assume the
    | firm and its customers are Danish just because the first pilot is.
    |
    */

    'default_phone_region' => env('INBOX_DEFAULT_PHONE_REGION', 'DK'),

    /*
    |--------------------------------------------------------------------------
    | SMS channel
    |--------------------------------------------------------------------------
    |
    | transport: how texts leave the building. "log" writes them to the log
    | and invents a plausible provider id, so development and the test suite
    | need no provider account and text nobody's real phone. It is currently
    | the only one: no SMS provider is wired up yet.
    |
    */

    'sms' => [
        'transport' => env('SMS_TRANSPORT', 'log'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email channel
    |--------------------------------------------------------------------------
    |
    | transport: how email leaves the building. "log" writes it to the log,
    | so development and the test suite send nothing to anybody. "mail" goes
    | through Laravel's own mailer, which means Mailpit in development.
    | "mailgun" posts to Mailgun's HTTP API — production's transport, since
    | Mailgun issues SMTP credentials per domain and we send from one domain
    | per firm (docs/sinch-plan.md decision 3).
    |
    | Defaults to "log" for the same reason SMS does: a developer should have
    | to opt in before anything can reach a real mailbox.
    |
    | webhook_token: a secret path segment on the inbound webhook's URL, so
    | the endpoint is not guessable. It is not the authentication — Mailgun's
    | signature is (VerifyMailgunSignature) — but a second fence costs
    | nothing.
    |
    */

    'email' => [
        'transport' => env('EMAIL_TRANSPORT', 'log'),
        'webhook_token' => env('INBOX_EMAIL_WEBHOOK_TOKEN'),

        /*
         | ingest_domain: the domain our ingest addresses live on. A firm
         | keeps its own mailbox and forwards it to `<random alias>@` this
         | domain (docs/email-plan.md decision 3), so it has to be one the
         | provider receives for. Not a secret.
         |
         | forwarding_check_sender: who the forwarding round trip's test mail
         | comes from (decision 13). It must survive the forward unchanged,
         | which is one of the things the check looks at.
         |
         | domain_verifier: who answers "may we send as this domain?".
         | "manual" says it cannot tell, and leaves the stamp to an operator
         | who has looked in the provider's console
         | (app:verify-email-address --dns-verified). The provider's own
         | domain API slots in here when it is wired up.
         */
        'ingest_domain' => env('INBOX_EMAIL_INGEST_DOMAIN', 'ingest.localhost'),
        'forwarding_check_sender' => env('INBOX_EMAIL_FORWARDING_CHECK_SENDER'),
        'domain_verifier' => env('EMAIL_DOMAIN_VERIFIER', 'manual'),

        /*
         | Mailgun, EU region (docs/product.md → "First customer and launch
         | scope"). Used by EMAIL_TRANSPORT=mailgun, EMAIL_DOMAIN_VERIFIER=
         | mailgun and the inbound webhook.
         |
         | api_key and webhook_signing_key are two different credentials —
         | Mailgun's dashboard shows both, and signing webhooks with the API
         | key is the classic mistake. Both are pinned empty in tests.
         |
         | allowed_recipients: outside production, the Mailgun transport
         | refuses any recipient not on this comma-separated list (exact
         | addresses, or "@domain" for a whole domain), so a developer
         | testing against a real account can never mail a real customer.
         | Empty means nobody. Ignored in production.
         */
        'mailgun' => [
            'endpoint' => env('MAILGUN_ENDPOINT', 'https://api.eu.mailgun.net'),
            'api_key' => env('MAILGUN_API_KEY'),
            'webhook_signing_key' => env('MAILGUN_WEBHOOK_SIGNING_KEY'),
            'allowed_recipients' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('INBOX_EMAIL_DEV_ALLOWED_RECIPIENTS', '')),
            ))),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Photo upload links
    |--------------------------------------------------------------------------
    |
    | What a customer may hand in through a texted link, and for how long.
    | This is the only unauthenticated way to write into the inbox, so every
    | limit on it is deliberate — but the limit is on each submission, not on
    | the link's lifetime: a link keeps taking files, in as many visits as it
    | takes, until it expires or is replaced. Capping the total would turn a
    | job that produces more photos than expected into a support request.
    |
    | link_ttl_days is long enough for a job that produces photos over several
    | days from one text, short enough that a forwarded message does not stay
    | live indefinitely.
    |
    | max_total_kilobytes is the one size limit: the sum of everything in a
    | single submission, not a per-file or per-count rule — simpler to reason
    | about than two separate ceilings, and matches how someone actually
    | thinks about "how much can I send at once."
    |
    */

    'uploads' => [
        'link_ttl_days' => (int) env('INBOX_UPLOAD_LINK_TTL_DAYS', 7),
        'max_total_kilobytes' => (int) env('INBOX_UPLOAD_MAX_TOTAL_KILOBYTES', 25600),
    ],

];
