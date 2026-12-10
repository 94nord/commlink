<?php

namespace App\Invitations\Content;

use App\Invitations\Actions\InvitationActionRegistry;

/**
 * Fills an invitation's placeholders for one recipient.
 *
 * Content is written once, channel-neutral, with `{navn}`, `{adresse}`,
 * `{link}`, `{deadline}` and whatever the action adds (`{booket_tid}` for
 * booking). Values are escaped into the HTML body and used as they are in
 * the subject, which is plain text.
 */
class InvitationRenderer
{
    /** The placeholders every invitation has, whatever its action. */
    public const SHARED = ['navn', 'adresse', 'link'];

    public function __construct(private readonly InvitationActionRegistry $actions) {}

    /**
     * The placeholders this invitation may use. `{deadline}` only exists
     * when there is a deadline to fill it with.
     *
     * @return list<string>
     */
    public function placeholders(string $action, bool $hasDeadline): array
    {
        return [
            ...self::SHARED,
            ...($hasDeadline ? ['deadline'] : []),
            ...$this->actions->get($action)->placeholders(),
        ];
    }

    /**
     * Every `{name}` the text uses, once each, in order of appearance.
     *
     * @return list<string>
     */
    public function used(string $text): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  array<string, string>  $values  placeholder => value, without `link`
     */
    public function render(string $action, string $subject, string $bodyHtml, array $values, string $link): RenderedInvitation
    {
        $plain = [];
        $escaped = [];

        foreach ($values as $name => $value) {
            $plain['{'.$name.'}'] = $value;
            $escaped['{'.$name.'}'] = e($value);
        }

        return new RenderedInvitation(
            subject: strtr($subject, $plain),
            bodyHtml: strtr($bodyHtml, $escaped),
            link: $link,
            linkLabel: $this->actions->get($action)->linkLabel(),
        );
    }
}
