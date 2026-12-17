<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConversationRequest extends FormRequest
{
    /**
     * Compose needs to know who it is writing to: an address, a known
     * customer, or both (which is how an address gets attached to a customer
     * we hold none for).
     *
     * The address may be a phone number or a mailbox, and which one decides
     * the channel. Which it is falls to `AddressType::sniff()`, and whether
     * it is usable to that kind's validator — a form request cannot rule on
     * the shape of a value before knowing what kind of thing it is.
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            // Where the channel carries formatting (email); the plain body is
            // then derived from it, as on a reply.
            'bodyHtml' => ['nullable', 'string'],
            'footer' => ['sometimes', 'boolean'],
            // Names the exchange on a channel that threads (email). Left out,
            // the address's default exchange is used, as on SMS.
            'subject' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255', 'required_without:customerId'],
            // The sag this first message is about; only with a customer,
            // whose own sag it must be (checked in the controller).
            'caseFileId' => ['nullable', 'integer'],
            // Tags put on the conversation as this goes out (decided after
            // docs/cases-plan.md, slice 6): the firm's own, checked in the
            // controller.
            'tagIds' => ['sometimes', 'array', 'max:20'],
            'tagIds.*' => ['integer', 'distinct'],
            'customerId' => [
                'nullable',
                'integer',
                'required_without:address',
                Rule::exists('customers', 'id')
                    ->where('corporation_id', $this->user()->corporation_id)
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'address.required_without' => __('inbox.say_who_this_is_going_to'),
            'customerId.required_without' => __('inbox.say_who_this_is_going_to'),
            'customerId.exists' => __('customers.not_found'),
        ];
    }
}
