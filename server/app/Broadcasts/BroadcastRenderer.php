<?php

namespace App\Broadcasts;

use App\Enums\BroadcastAudience;
use App\Models\BroadcastRecipient;

/**
 * Fills an udsendelse's placeholders for one recipient (docs/cases-plan.md,
 * decision 22): `{navn}` always, and `{sag}`, `{sagsnr}` and `{adresse}`
 * when it goes to sager. Its own small renderer rather than the
 * invitations' one, which belongs to a shelved module and knows about
 * links and actions this has no use for.
 *
 * Values are escaped into the HTML body and used as they are in the
 * subject, which is plain text.
 */
class BroadcastRenderer
{
    /**
     * @return list<string>
     */
    public function placeholders(BroadcastAudience $audience): array
    {
        return $audience === BroadcastAudience::CaseFiles
            ? ['navn', 'sag', 'sagsnr', 'adresse']
            : ['navn'];
    }

    /**
     * Every `{name}` the text uses that this audience cannot fill.
     *
     * @return list<string>
     */
    public function unknown(BroadcastAudience $audience, string $text): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $matches);

        return array_values(array_diff(array_unique($matches[1]), $this->placeholders($audience)));
    }

    /**
     * @return array{subject: string, html: string}
     */
    public function render(BroadcastAudience $audience, string $subject, string $bodyHtml, BroadcastRecipient $recipient): array
    {
        $values = ['navn' => (string) $recipient->customer?->name];

        if ($audience === BroadcastAudience::CaseFiles) {
            $values += [
                'sag' => (string) $recipient->caseFile?->title,
                'sagsnr' => (string) $recipient->caseFile?->reference,
                'adresse' => (string) $recipient->caseFile?->address,
            ];
        }

        $plain = [];
        $escaped = [];

        foreach ($values as $name => $value) {
            $plain['{'.$name.'}'] = $value;
            $escaped['{'.$name.'}'] = e($value);
        }

        return [
            'subject' => strtr($subject, $plain),
            'html' => strtr($bodyHtml, $escaped),
        ];
    }
}
