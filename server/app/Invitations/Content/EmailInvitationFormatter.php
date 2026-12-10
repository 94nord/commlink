<?php

namespace App\Invitations\Content;

/**
 * The email form of an invitation: the link becomes a button where the text
 * put `{link}`, or after the text when it put it nowhere — an invitation
 * without its link would be no use to anybody.
 */
class EmailInvitationFormatter
{
    /**
     * @return array{subject: string, html: string}
     */
    public function format(RenderedInvitation $invitation): array
    {
        $button = sprintf(
            '<p><a href="%s" style="display:inline-block;padding:12px 20px;border-radius:6px;background:#18181b;color:#ffffff;text-decoration:none;font-weight:600">%s</a></p>',
            e($invitation->link),
            e($invitation->linkLabel),
        );

        $html = str_contains($invitation->bodyHtml, '{link}')
            ? str_replace(['<p>{link}</p>', '{link}'], [$button, $button], $invitation->bodyHtml)
            : $invitation->bodyHtml.$button;

        return ['subject' => $invitation->subject, 'html' => $html];
    }
}
