<?php

namespace App\Http\Controllers;

use App\Enums\AddressType;
use App\Http\Requests\StoreCustomerEmailRequest;
use App\Inbox\Actions\AddCustomerAddress;
use App\Inbox\Actions\RemoveCustomerAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The mailboxes a customer can be reached at.
 *
 * The mirror of CustomerPhoneController, and deliberately a separate class
 * rather than one address controller: the two differ only in which
 * AddressType they name and which key their errors land on, and keeping them
 * apart means neither endpoint has to be told what kind of address it is
 * being handed.
 *
 * Not admin-gated, for the same reason as numbers: everyone in a corporation
 * is an admin (D2), and any staff member can already take an address off a
 * person from the inbox side.
 */
class CustomerEmailController extends Controller
{
    public function store(StoreCustomerEmailRequest $request, int $customer, AddCustomerAddress $add): JsonResponse
    {
        $customer = $request->user()->corporation->customers()->findOrFail($customer);

        // errorKey so a refusal — the address is already a named customer's —
        // comes back on the field the form actually has.
        $identity = $add->handle($customer, AddressType::Email, $request->validated('email'), errorKey: 'email');

        return response()->json([
            'email' => ['id' => $identity->id, 'value' => $identity->value],
        ], 201);
    }

    public function destroy(Request $request, int $customer, int $email, RemoveCustomerAddress $remove): Response
    {
        $corporation = $request->user()->corporation;
        $customer = $corporation->customers()->findOrFail($customer);

        // Scoped through the customer: you cannot take somebody else's
        // mailbox off this record.
        $identity = $customer->identities()->findOrFail($email);

        $remove->handle($identity);

        return response()->noContent();
    }
}
