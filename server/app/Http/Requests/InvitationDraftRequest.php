<?php

namespace App\Http\Requests;

use App\Invitations\Actions\InvitationActionRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An invitation draft as the form sends it — saved whole, every time — and
 * the same shape for the preview, which computes from it without saving.
 *
 * The preview is lenient where the form is mid-edit: no title needed, and
 * recipient rows are not checked here at all — the preview reports on each
 * row instead (RecipientRows), so a half-pasted list can still be shown with
 * its problems marked.
 *
 * Times are wall-clock: dates `Y-m-d`, times `H:i`, the deadline
 * `Y-m-d\TH:i`, all in the firm's timezone (docs/invitations-plan.md,
 * decision 37).
 */
class InvitationDraftRequest extends FormRequest
{
    public function isPreview(): bool
    {
        return $this->routeIs('invitations.preview');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $corporationId = $this->user()->corporation_id;
        $staff = Rule::exists('staff', 'id')->where('corporation_id', $corporationId)->whereNull('deleted_at');
        $customer = Rule::exists('customers', 'id')->where('corporation_id', $corporationId)->whereNull('deleted_at');

        $rules = [
            'title' => [$this->isPreview() ? 'nullable' : 'required', 'string', 'max:200'],
            'action' => ['sometimes', 'string', Rule::in(app(InvitationActionRegistry::class)->keys())],
            'subject' => ['nullable', 'string', 'max:200'],
            'body_html' => ['nullable', 'string', 'max:50000'],
            'deadline' => ['nullable', 'date_format:Y-m-d\TH:i'],

            'schedule' => ['required', 'array'],
            'schedule.visit_minutes' => ['required', 'integer', 'min:5', 'max:480'],
            'schedule.gap_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'schedule.rounding_minutes' => ['required', 'integer', Rule::in([0, 15, 30, 60])],
            'schedule.notice_hours' => ['required', 'integer', 'min:0', 'max:720'],
            'schedule.staff_ids' => ['present', 'array', 'max:50'],
            'schedule.staff_ids.*' => ['integer', 'distinct', $staff],
            'schedule.days' => ['present', 'array', 'max:90'],
            'schedule.days.*.date' => ['required', 'date_format:Y-m-d'],
            'schedule.days.*.starts_at' => ['required', 'date_format:H:i'],
            'schedule.days.*.ends_at' => ['required', 'date_format:H:i'],
            'schedule.days.*.staff_id' => ['nullable', 'integer', 'in_array:schedule.staff_ids.*'],
            'schedule.breaks' => ['present', 'array', 'max:200'],
            'schedule.breaks.*.date' => ['nullable', 'date_format:Y-m-d'],
            'schedule.breaks.*.starts_at' => ['required', 'date_format:H:i'],
            'schedule.breaks.*.ends_at' => ['required', 'date_format:H:i'],
            'schedule.breaks.*.staff_id' => ['nullable', 'integer', 'in_array:schedule.staff_ids.*'],

            'recipients' => ['present', 'array', 'max:1000'],
        ];

        if ($this->isPreview()) {
            return $rules + [
                // The saved draft being edited, if any — for its timezone.
                'invitation_id' => ['nullable', 'integer'],
                'recipients.*' => ['array'],
            ];
        }

        // A row is a customer from the list, or a new person: email, name
        // and address all required. A customer's address may still be empty
        // on a draft; sending is what requires it.
        return $rules + [
            'recipients.*.customer_id' => ['nullable', 'integer', $customer],
            'recipients.*.email' => ['required_without:recipients.*.customer_id', 'nullable', 'string', 'email', 'max:255'],
            'recipients.*.name' => ['required_without:recipients.*.customer_id', 'nullable', 'string', 'max:200'],
            'recipients.*.address' => ['required_without:recipients.*.customer_id', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Names a person reads in an error, instead of `recipients.5.email`.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => __('invitations.attribute_title'),
            'deadline' => __('invitations.attribute_deadline'),
            'schedule.visit_minutes' => __('invitations.attribute_visit_minutes'),
            'schedule.gap_minutes' => __('invitations.attribute_gap_minutes'),
            'schedule.notice_hours' => __('invitations.attribute_notice_hours'),
            'schedule.staff_ids.*' => __('invitations.attribute_staff'),
            'schedule.days.*.date' => __('invitations.attribute_date'),
            'schedule.days.*.starts_at' => __('invitations.attribute_starts_at'),
            'schedule.days.*.ends_at' => __('invitations.attribute_ends_at'),
            'schedule.breaks.*.starts_at' => __('invitations.attribute_starts_at'),
            'schedule.breaks.*.ends_at' => __('invitations.attribute_ends_at'),
            'recipients.*.customer_id' => __('invitations.attribute_customer'),
            'recipients.*.email' => __('invitations.attribute_email'),
            'recipients.*.name' => __('invitations.attribute_name'),
            'recipients.*.address' => __('invitations.attribute_address'),
        ];
    }

    /**
     * Rules across fields: every window and break ends after it starts, and
     * a deadline may not lie after the last visit day.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                foreach (['days', 'breaks'] as $kind) {
                    foreach ($this->input("schedule.{$kind}", []) as $index => $row) {
                        if ($row['ends_at'] <= $row['starts_at']) {
                            $validator->errors()->add("schedule.{$kind}.{$index}.ends_at", __('invitations.ends_before_start'));
                        }
                    }
                }

                $dates = array_column($this->input('schedule.days', []), 'date');
                $deadline = $this->input('deadline');

                if ($deadline !== null && $dates !== []) {
                    $timezone = $this->timezone();
                    $lastDayEnd = CarbonImmutable::parse(max($dates), $timezone)->endOfDay();

                    if (CarbonImmutable::parse($deadline, $timezone)->gt($lastDayEnd)) {
                        $validator->errors()->add('deadline', __('invitations.deadline_after_last_day'));
                    }
                }
            },
        ];
    }

    /**
     * The zone the draft's wall-clock times are in: its schedule's when it
     * has one, else the firm's — which is what a new schedule will copy.
     */
    public function timezone(): string
    {
        $corporation = $this->user()->corporation;
        $invitation = $this->route('invitation') ?? $this->input('invitation_id');

        if ($invitation !== null) {
            $timezone = $corporation->invitations()
                ->whereKey((int) $invitation)
                ->first()
                ?->bookingSchedule
                ?->timezone;

            if ($timezone !== null) {
                return $timezone;
            }
        }

        return $corporation->timezone;
    }
}
