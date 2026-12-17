<?php

namespace App\Enums;

enum BroadcastRecipientStatus: string
{
    /** Waiting to go out — on a draft, or queued after sending. */
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
    /** No email address: listed so nobody wonders, never sent to. */
    case Skipped = 'skipped';
}
