<?php

namespace App\Inbox\Email\Verification;

/**
 * One way a forwarded test mail can come back wrong.
 *
 * Each is something routing or threading depends on, so each is a reason
 * not to let the address send. The explanations are for the operator, who
 * has to tell the firm what to change.
 */
enum ForwardingFailure: string
{
    case WrongIngestAddress = 'wrong_ingest_address';
    case FromRewritten = 'from_rewritten';
    case MessageIdReplaced = 'message_id_replaced';
    case HeaderStripped = 'header_stripped';
    case MarkedAsSpam = 'marked_as_spam';

    public function explanation(): string
    {
        return match ($this) {
            self::WrongIngestAddress => 'It arrived, but at a different ingest address than this mailbox\'s own. The forward points at the wrong address.',
            self::FromRewritten => 'The sender was rewritten to the firm\'s own mailbox. That is a client-side "Forward", not a server-side redirect — we would not know which customer wrote.',
            self::MessageIdReplaced => 'The Message-ID was replaced on the way. Replies would no longer thread.',
            self::HeaderStripped => 'Headers were stripped or rewritten on the way (often a distribution group or Google Group). Use a mailbox or forward-only alias with a redirect instead.',
            self::MarkedAsSpam => 'The provider marked the forwarded mail as spam, and spam is dropped before it reaches the inbox.',
        };
    }
}
