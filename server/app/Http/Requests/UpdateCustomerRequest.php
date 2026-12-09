<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // A name is the only thing genuinely required; plenty of
            // customers are a name and a mobile number.
            //
            // No 'email' or 'phone' here: addresses are identities with
            // their own endpoints, so this form cannot reach them. It used
            // to, and an absent email read as "remove the mailbox" — which
            // made renaming somebody delete the address they were reachable
            // at.
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }
}
