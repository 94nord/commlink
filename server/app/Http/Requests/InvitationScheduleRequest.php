<?php

namespace App\Http\Requests;

/**
 * A sent invitation's rules and deadline, edited from its Tidsplan tab —
 * the schedule part of the draft form, validated the same way, and nothing
 * else: title, content and recipients are not edited here.
 */
class InvitationScheduleRequest extends InvitationDraftRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_filter(
            parent::rules(),
            fn (string $field) => $field === 'deadline' || $field === 'schedule' || str_starts_with($field, 'schedule.'),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
