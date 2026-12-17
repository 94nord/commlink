<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCaseFileRequest extends FormRequest
{
    /**
     * The sag's own details. The customer is not among them: a sag belongs
     * to the person it was opened for, and moving it would move its history
     * with it.
     *
     * @return array<string, list<string>>
     */
    public static function detailRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            // The firm's own case number, free text (docs/cases-plan.md,
            // open question 5): not unique, since nothing yet says it must be.
            'reference' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function rules(): array
    {
        return self::detailRules();
    }
}
