<?php

namespace App\Invitations\Drafts;

use App\Enums\AddressType;
use App\Inbox\Support\HtmlSanitizer;
use App\Invitations\Actions\BookingAction;
use App\Invitations\Booking\Availability;
use App\Invitations\Booking\ScheduleRules;
use App\Invitations\Content\DanishDates;
use App\Invitations\Content\EmailInvitationFormatter;
use App\Invitations\Content\InvitationRenderer;
use App\Models\Corporation;
use App\Support\FrontendUrl;
use Carbon\CarbonImmutable;

/**
 * Everything the form shows beside itself, computed from the form as it is —
 * saved or not — so the summary and the saved draft can never disagree
 * (docs/invitations-plan.md, decision 18).
 *
 * Counts are a warning, never a block. Free times are counted from now,
 * without the notice: this is the planner's view of capacity, not what a
 * recipient would be offered at this minute.
 */
class DraftPreview
{
    public function __construct(
        private readonly Availability $availability,
        private readonly RecipientRows $recipientRows,
        private readonly InvitationRenderer $renderer,
        private readonly EmailInvitationFormatter $email,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated by InvitationDraftRequest (preview)
     * @return array<string, mixed>
     */
    public function build(Corporation $corporation, array $data, string $timezone): array
    {
        $action = $data['action'] ?? BookingAction::KEY;
        $rules = ScheduleRules::fromArray($data['schedule'], $timezone);
        $free = $this->availability->forRules($rules, CarbonImmutable::now());
        $recipients = $this->recipientRows->resolve($corporation, $data['recipients']);
        $counted = array_values(array_filter($recipients, fn ($r) => in_array($r['status'], ['customer', 'existing', 'new'], true)));
        $dates = array_values(array_unique(array_column($rules->days, 'date')));
        sort($dates);

        $deadline = filled($data['deadline'] ?? null) ? CarbonImmutable::parse($data['deadline'], $timezone) : null;
        $subject = (string) ($data['subject'] ?? '');
        $body = filled($data['body_html'] ?? null) ? $this->sanitizer->sanitize($data['body_html']) : '';

        return [
            'counts' => [
                'staff' => count($rules->staffIds),
                'free' => $free->count(),
                'recipients' => count($counted),
                'enough' => $free->count() >= count($counted),
            ],
            'days' => $this->days($dates, $free->byStaff, $timezone),
            'default_deadline' => $dates === []
                ? null
                : CarbonImmutable::parse($dates[0], $timezone)->subDay()->setTime(23, 59)->format('Y-m-d\TH:i'),
            'warnings' => $this->warnings($corporation, $action, $subject.' '.$body, $deadline, $dates, $timezone, $free->count(), $counted),
            'recipients' => array_map(fn (array $r) => [
                'status' => $r['status'],
                'customer' => $r['customer'] === null ? null : ['id' => $r['customer']->id, 'name' => $r['customer']->name],
                'errors' => $r['errors'],
            ], $recipients),
            'email' => $this->email->format($this->renderer->render(
                $action,
                $subject,
                $body,
                $this->sampleValues($counted[0] ?? null, $deadline, $timezone),
                FrontendUrl::to('/b/eksempel'),
            ), $corporation->email_footer_html),
        ];
    }

    /**
     * Per visit day, each free start and how many staff are free at it.
     *
     * @param  list<string>  $dates
     * @param  array<int, list<CarbonImmutable>>  $byStaff
     * @return list<array{date: string, times: list<array{time: string, free: int}>}>
     */
    private function days(array $dates, array $byStaff, string $timezone): array
    {
        $perDay = array_fill_keys($dates, []);

        foreach ($byStaff as $times) {
            foreach ($times as $time) {
                $local = $time->setTimezone($timezone);
                $date = $local->format('Y-m-d');
                $clock = $local->format('H:i');
                $perDay[$date][$clock] = ($perDay[$date][$clock] ?? 0) + 1;
            }
        }

        $days = [];
        foreach ($perDay as $date => $times) {
            ksort($times);
            $days[] = [
                'date' => $date,
                'times' => array_map(fn ($time, $count) => ['time' => $time, 'free' => $count], array_keys($times), $times),
            ];
        }

        return $days;
    }

    /**
     * @param  list<string>  $dates
     * @param  list<array<string, mixed>>  $counted
     * @return list<array<string, mixed>>
     */
    private function warnings(
        Corporation $corporation,
        string $action,
        string $content,
        ?CarbonImmutable $deadline,
        array $dates,
        string $timezone,
        int $free,
        array $counted,
    ): array {
        $warnings = [];

        if ($free < count($counted)) {
            $warnings[] = ['code' => 'too_few_times', 'free' => $free, 'recipients' => count($counted)];
        }

        if ($deadline !== null && $dates !== [] && $deadline->gt(CarbonImmutable::parse($dates[0], $timezone))) {
            $warnings[] = ['code' => 'deadline_after_first_day'];
        }

        $used = $this->renderer->used($content);

        if ($deadline === null && in_array('deadline', $used, true)) {
            $warnings[] = ['code' => 'deadline_placeholder_without_deadline'];
        }

        $unknown = array_values(array_diff($used, $this->renderer->placeholders($action, true)));
        if ($unknown !== []) {
            $warnings[] = ['code' => 'unknown_placeholders', 'placeholders' => $unknown];
        }

        $missing = count(array_filter($counted, fn ($r) => $r['row']['address'] === null));
        if ($missing > 0) {
            $warnings[] = ['code' => 'missing_addresses', 'count' => $missing];
        }

        // A customer from the list may have no email to send to; a new row
        // always has one.
        $withoutEmail = count(array_filter($counted, fn ($r) => $r['customer'] !== null && $r['row']['identity_id'] === null && $r['customer']->email === null));
        if ($withoutEmail > 0) {
            $warnings[] = ['code' => 'missing_emails', 'count' => $withoutEmail];
        }

        if ($corporation->primaryAddress(AddressType::Email) === null) {
            $warnings[] = ['code' => 'no_email_address'];
        }

        return $warnings;
    }

    /**
     * The first recipient's values, or an example when there is none yet.
     *
     * @param  ?array<string, mixed>  $recipient
     * @return array<string, string>
     */
    private function sampleValues(?array $recipient, ?CarbonImmutable $deadline, string $timezone): array
    {
        $values = [
            'navn' => $recipient === null
                ? 'Jens Hansen'
                : (string) ($recipient['customer']?->name ?? $recipient['row']['name']),
            'adresse' => $recipient === null
                ? 'Eksempelvej 1, 2. tv'
                : (string) ($recipient['row']['address'] ?? ''),
        ];

        if ($deadline !== null) {
            $values['deadline'] = DanishDates::deadline($deadline, $timezone);
        }

        return $values;
    }
}
