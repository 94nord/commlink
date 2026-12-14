<?php

namespace App\Invitations\Content;

use App\Inbox\Support\HtmlSanitizer;

/**
 * The email form of an invitation: the link becomes a button where the text
 * put `{link}`, or after the text when it put it nowhere — an invitation
 * without its link would be no use to anybody.
 *
 * The plain-text form is built alongside rather than stripped from the HTML:
 * stripping would keep the button's label and lose its address, leaving a
 * text-only mail client with "Book en tid" and nowhere to go.
 *
 * The firm's footer, when it has one, goes last — under the link, as under
 * every email the firm sends.
 */
class EmailInvitationFormatter
{
    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    /**
     * @return array{subject: string, html: string, text: string}
     */
    public function format(RenderedInvitation $invitation, ?string $footerHtml = null): array
    {
        $footer = filled($footerHtml) ? '<div style="margin-top:24px">'.$footerHtml.'</div>' : '';

        $button = sprintf(
            '<p><a href="%s" style="display:inline-block;padding:12px 20px;border-radius:6px;background:#18181b;color:#ffffff;text-decoration:none;font-weight:600">%s</a></p>',
            e($invitation->link),
            e($invitation->linkLabel),
        );

        $plainLink = '<p>'.e($invitation->linkLabel).': '.e($invitation->link).'</p>';

        return [
            'subject' => $invitation->subject,
            'html' => $this->place($invitation->bodyHtml, $button).$footer,
            'text' => $this->sanitizer->toPlainText($this->place($invitation->bodyHtml, $plainLink).$footer),
        ];
    }

    private function place(string $bodyHtml, string $link): string
    {
        return str_contains($bodyHtml, '{link}')
            ? str_replace(['<p>{link}</p>', '{link}'], [$link, $link], $bodyHtml)
            : $bodyHtml.$link;
    }
}
