<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proves a webhook came from Mailgun: `hex(HMAC-SHA256(key, timestamp .
 * token))` against the posted `signature`. Inbound routes post the three as
 * form fields; delivery-event webhooks post JSON with them under
 * `signature`. Both are read.
 *
 * The key is Mailgun's **HTTP webhook signing key** — a different credential
 * from the API key, though the dashboard shows them side by side. Signing
 * with the API key is the classic mistake, and it fails here, closed.
 *
 * Fails closed when no key is configured: an unverified public endpoint
 * that writes into a firm's inbox is worse than a broken one.
 *
 * Replay: a signed request is replayable as-is, so a token that was already
 * *processed* is refused. Only a successful response marks it, so a delivery
 * we failed on can still come back as Mailgun's retry. The age limit is
 * generous because Mailgun's retries run for about eight hours and may carry
 * the original signature.
 */
class VerifyMailgunSignature
{
    /** Mailgun retries for ~8 hours; accept a little beyond that. */
    private const MAX_AGE_SECONDS = 9 * 60 * 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('inbox.email.mailgun.webhook_signing_key');

        abort_if($key === '', 401);

        // A route POST carries the three as form fields; an event webhook
        // posts JSON with them nested under `signature`.
        $nested = $request->input('signature');
        $nested = is_array($nested) ? $nested : null;

        $timestamp = $this->field($nested === null ? $request->input('timestamp') : ($nested['timestamp'] ?? null));
        $token = $this->field($nested === null ? $request->input('token') : ($nested['token'] ?? null));
        $signature = $this->field($nested === null ? $request->input('signature') : ($nested['signature'] ?? null));

        abort_if($timestamp === '' || $token === '' || $signature === '', 401);
        abort_unless(ctype_digit($timestamp), 401);

        abort_unless(hash_equals(hash_hmac('sha256', $timestamp.$token, $key), $signature), 401);

        abort_if(abs(now()->getTimestamp() - (int) $timestamp) > self::MAX_AGE_SECONDS, 401);

        $seen = 'mailgun-webhook-token:'.hash('sha256', $token);

        // Already handled: say so politely, so Mailgun stops, and do nothing.
        if (Cache::has($seen)) {
            return response()->noContent();
        }

        $response = $next($request);

        if ($response->isSuccessful()) {
            Cache::put($seen, true, self::MAX_AGE_SECONDS);
        }

        return $response;
    }

    private function field(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
