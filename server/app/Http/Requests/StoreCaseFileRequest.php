<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCaseFileRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Only a customer of the user's own corporation, and a live one —
            // an erased person cannot be given new work.
            'customer_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')
                    ->where('corporation_id', $this->user()->corporation_id)
                    ->whereNull('deleted_at'),
            ],
            ...UpdateCaseFileRequest::detailRules($this->user()->corporation_id),
        ];
    }
}
