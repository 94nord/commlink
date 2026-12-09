<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreConversationNoteRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            // What the TipTap editor produced. Never trusted: the controller
            // sanitizes it and derives `body` from it, the same as an
            // outbound message.
            'bodyHtml' => ['nullable', 'string'],
        ];
    }
}
