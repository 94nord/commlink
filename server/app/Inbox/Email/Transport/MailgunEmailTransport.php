<?php

namespace App\Inbox\Email\Transport;

use App\Inbox\Email\OutboundEmail;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Mailgun's HTTP API, EU region — production's way out.
 *
 * HTTP rather than SMTP because Mailgun issues SMTP credentials per sending
 * domain and we send from one domain per firm; the API takes one key and
 * names the domain in the path (`docs/sinch-plan.md` decision 3). The
 * sending domain is the From address's, unless the address names another
 * (`corporation_addresses.sending_domain`): Mailgun has firms add
 * `mg.firma.dk`, which then sends as `kontakt@firma.dk` (DMARC aligns
 * relaxed on the shared organisational domain).
 *
 * Our own `Message-ID` goes out as `h:Message-Id` and is what we return, so
 * threading is identical to every other transport. Tracking is switched off
 * per message: open pixels and rewritten links have no place in a plumber's
 * reply to a customer, and no consent basis either.
 *
 * Outside production, only recipients on `allowed_recipients` are mailed,
 * so a developer testing against a real account cannot reach a real
 * customer. That fence is here, in the transport, because this is the one
 * place every send passes through.
 */
class MailgunEmailTransport implements EmailTransport
{
    /**
     * @param  list<string>  $allowedRecipients
     */
    public function __construct(
        private readonly Http $http,
        private readonly string $endpoint,
        private readonly ?string $apiKey,
        private readonly bool $production,
        private readonly array $allowedRecipients,
    ) {}

    public function send(OutboundEmail $email): string
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new RuntimeException('EMAIL_TRANSPORT=mailgun needs MAILGUN_API_KEY.');
        }

        if (! $this->production && ! $this->allowed($email->to)) {
            throw ValidationException::withMessages([
                'body' => __('inbox.email_recipient_not_allowed', ['address' => $email->to]),
            ]);
        }

        $domain = Str::lower($email->sendingDomain ?: Str::after($email->from, '@'));

        $fields = [
            'from' => $email->from,
            'to' => $email->to,
            'subject' => $email->subject,
            'text' => $email->text,
            'h:Message-Id' => '<'.$email->messageId.'>',
            'o:tracking' => 'no',
            'o:tracking-clicks' => 'no',
            'o:tracking-opens' => 'no',
        ];

        if ($email->html !== null) {
            $fields['html'] = $email->html;
        }

        if ($email->inReplyTo !== null) {
            $fields['h:In-Reply-To'] = '<'.$email->inReplyTo.'>';
        }

        if ($email->references !== []) {
            $fields['h:References'] = implode(' ', array_map(fn (string $id) => '<'.$id.'>', $email->references));
        }

        foreach ($email->headers as $name => $value) {
            $fields['h:'.$name] = $value;
        }

        try {
            $this->http
                ->withBasicAuth('api', $this->apiKey)
                ->asForm()
                ->post(rtrim($this->endpoint, '/').'/v3/'.rawurlencode($domain).'/messages', $fields)
                ->throw();
        } catch (RequestException $e) {
            // A 4xx is Mailgun refusing this message — a bad address, an
            // unverified domain — which retrying will not change, so it is
            // said to the person who pressed send. Anything else is
            // transient and is left to fail loudly (and a queued send to
            // retry).
            if ($e->response->clientError()) {
                throw ValidationException::withMessages([
                    'body' => __('inbox.email_send_refused', [
                        'reason' => (string) ($e->response->json('message') ?? $e->response->status()),
                    ]),
                ]);
            }

            throw $e;
        }

        return $email->messageId;
    }

    private function allowed(string $recipient): bool
    {
        $recipient = Str::lower(trim($recipient));

        foreach ($this->allowedRecipients as $entry) {
            $entry = Str::lower($entry);

            if (str_starts_with($entry, '@') ? str_ends_with($recipient, $entry) : $recipient === $entry) {
                return true;
            }
        }

        return false;
    }
}
