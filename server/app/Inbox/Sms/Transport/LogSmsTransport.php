<?php

namespace App\Inbox\Sms\Transport;

use App\Inbox\Sms\OutboundSms;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes the text to the log instead of sending it. The default everywhere
 * except production, so a developer can work the whole inbox — compose,
 * reply, read the thread back — without an account at any provider.
 */
class LogSmsTransport implements SmsTransport
{
    public function send(OutboundSms $sms): ?string
    {
        Log::info('SMS (not actually sent — log transport)', [
            'from' => $sms->from,
            'to' => $sms->to,
            'body' => $sms->body,
            'reference' => $sms->reference,
        ]);

        // A plausible provider id, so anything reading it downstream behaves
        // the same as it would in production.
        return 'SM'.Str::lower(Str::random(32));
    }
}
