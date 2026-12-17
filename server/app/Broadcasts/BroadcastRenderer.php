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
     * @return list<string>
     */
    public function placeholders(): array
    {
        return ['navn', ...self::CASE_PLACEHOLDERS];
    }

    /**
     * Every `{name}` the text uses that nothing can fill.
     *
     * @return list<string>
     */
    public function unknown(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return array_values(array_diff(array_unique($matches[1]), $this->placeholders()));
    }

    /**
     * The sag placeholders used without a fallback, when some row that
     * will be sent to is about no sag.
     *
     * @param  Collection<int, BroadcastRecipient>  $recipients
     * @return list<string>
     */
    public function needsFallback(string $text, Collection $recipients): array
    {
        $withoutCase = $recipients->where('status', BroadcastRecipientStatus::Pending)->whereNull('case_file_id');
        if ($withoutCase->isEmpty()) {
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
