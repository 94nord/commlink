<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateConversationNoteRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            'bodyHtml' => ['nullable', 'string'],
        ];
    }
}
