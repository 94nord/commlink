<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerEmailRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Shape only. Whether this corporation may actually hold the address
        // — and who holds it already — is AddCustomerAddress's call, the same
        // way it is for a number.
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
