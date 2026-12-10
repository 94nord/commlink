<?php

namespace App\Invitations\Content;

/**
 * An invitation's content for one recipient, with every placeholder filled
 * in except the link. It knows no channel: where the link goes and what it
 * looks like is each channel's decision (EmailInvitationFormatter for email,
 * from slice 8 an SMS formatter putting the bare URL last).
 *
 * `{link}` is left in the body as the marker for where the link belongs.
 */
final readonly class RenderedInvitation
{
    public function __construct(
        public string $subject,
        public string $bodyHtml,
        public string $link,
        public string $linkLabel,
    ) {}
}
