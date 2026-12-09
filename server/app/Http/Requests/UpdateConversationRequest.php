<?php

namespace App\Http\Requests;

use App\Enums\ConversationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateConversationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Status is the only thing about a conversation anybody sets by
            // hand. Ownership is not here because nothing writes owner_id
            // yet, and the awaiting clock is not here because it is derived
            // from the timeline rather than decided by anyone.
            'status' => ['required', Rule::enum(ConversationStatus::class)],
        ];
    }
}
