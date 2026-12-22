<?php

namespace App\Broadcasts;

use App\Enums\BroadcastRecipientStatus;
use App\Models\BroadcastRecipient;
use Illuminate\Support\Collection;

/**
 * Fills an udsendelse's placeholders for one recipient (docs/cases-plan.md,
 * decision 22): `{navn}`, and `{sag}`, `{sagsnr}` and `{adresse}` from the
 * sag the row is about. Its own small renderer rather than the invitations'
 * one, which belongs to a shelved module and knows about links and actions
 * this has no use for.
 *
 * A list can mix people with and without a sag, so a placeholder may carry
 * a fallback — `{sag|jeres opgave}` — used wherever its value is empty.
 * A sag placeholder without one cannot be sent to a row without a sag:
 * `needsFallback()` says which, so nobody gets an email reading "Om  på ".
 *
 * Values are escaped into the HTML body and used as they are in the
 * subject, which is plain text. A fallback is the sender's own text, so it
 * is left as written.
 */
class BroadcastRenderer
{
    private const PATTERN = '/\{([a-z_]+)(?:\|([^{}]*))?\}/u';

    /** Filled from the row's sag, so empty for a row without one. */
    private const CASE_PLACEHOLDERS = ['sag', 'sagsnr', 'adresse'];

    /**
     * What can be offered for these recipients: the sag placeholders only
     * when somebody who will be sent to is about a sag.
     *
     * @param  Collection<int, BroadcastRecipient>  $recipients
     * @return list<string>
     */
    public function placeholders(Collection $recipients): array
    {
        return $this->anyCase($recipients) ? ['navn', ...self::CASE_PLACEHOLDERS] : ['navn'];
    }

    /**
     * Every `{name}` the text uses that nothing can fill for these
     * recipients. A sag placeholder with a fallback always can be: it may be
     * left in a draft whose sager were taken off again.
     *
     * @param  Collection<int, BroadcastRecipient>  $recipients
     * @return list<string>
     */
    public function unknown(string $text, Collection $recipients): array
    {
        $known = $this->placeholders($recipients);
        preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER);

        return collect($matches)
            ->reject(fn (array $match) => in_array($match[1], $known, true)
                || (isset($match[2]) && in_array($match[1], self::CASE_PLACEHOLDERS, true)))
            ->map(fn (array $match) => $match[1])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, BroadcastRecipient>  $recipients
     */
    private function anyCase(Collection $recipients): bool
    {
        return $recipients->where('status', BroadcastRecipientStatus::Pending)->whereNotNull('case_file_id')->isNotEmpty();
    }

    /**
     * The sag placeholders used without a fallback, when the rows that will
     * be sent to are a mix: some about a sag, some not. With no sag at all
     * they are `unknown()` instead.
     *
     * @param  Collection<int, BroadcastRecipient>  $recipients
     * @return list<string>
     */
    public function needsFallback(string $text, Collection $recipients): array
    {
        $withoutCase = $recipients->where('status', BroadcastRecipientStatus::Pending)->whereNull('case_file_id');
        if ($withoutCase->isEmpty() || ! $this->anyCase($recipients)) {
            return [];
        }

        preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER);

        return collect($matches)
            ->filter(fn (array $match) => in_array($match[1], self::CASE_PLACEHOLDERS, true) && ! isset($match[2]))
            ->map(fn (array $match) => $match[1])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{subject: string, html: string}
     */
    public function render(string $subject, string $bodyHtml, BroadcastRecipient $recipient): array
    {
        $values = [
            'navn' => (string) $recipient->customer?->name,
            'sag' => (string) $recipient->caseFile?->title,
            'sagsnr' => (string) $recipient->caseFile?->reference,
            'adresse' => (string) $recipient->caseFile?->address,
        ];

        $fill = fn (bool $escape) => function (array $match) use ($values, $escape): string {
            if (! array_key_exists($match[1], $values)) {
                return $match[0];
            }

            $value = $values[$match[1]];
            if ($value === '') {
                return $match[2] ?? '';
            }

            return $escape ? e($value) : $value;
        };

        return [
            'subject' => preg_replace_callback(self::PATTERN, $fill(false), $subject),
            'html' => preg_replace_callback(self::PATTERN, $fill(true), $bodyHtml),
        ];
    }
}
