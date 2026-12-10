<?php

namespace App\Invitations\Drafts;

use App\Enums\AddressType;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Support\EmailAddress;
use Illuminate\Support\Collection;

/**
 * Makes sense of a draft's recipient rows, for saving and for the preview.
 *
 * Each row is a customer from the list (`customer_id`) or a new person
 * (`email`, `name`, `address`). A new person whose email already belongs to
 * a customer is that customer — linked, never changed (decision 8). Nobody is
 * created here: a new person becomes a customer when the invitation is sent.
 *
 * A recipient is a customer at an address (decision 7), so the same customer
 * at the same address twice is a duplicate, and the later row is left out.
 *
 * Statuses: `customer` (from the list), `existing` (email matched a
 * customer), `new`, `duplicate`, `invalid`.
 */
class RecipientRows
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{status: string, row: array{customer_id: ?int, identity_id: ?int, name: ?string, email: ?string, address: ?string}, customer: ?Customer, errors: list<string>}>
     */
    public function resolve(Corporation $corporation, array $rows): array
    {
        $customers = $corporation->customers()
            ->named()
            ->whereIn('id', array_filter(array_map(fn ($row) => is_numeric($row['customer_id'] ?? null) ? (int) $row['customer_id'] : null, $rows)))
            ->get()
            ->keyBy('id');

        $emails = array_values(array_unique(array_filter(array_map(
            fn ($row) => is_string($row['email'] ?? null) && EmailAddress::isValid($row['email']) ? EmailAddress::normalize($row['email']) : null,
            $rows,
        ))));

        $owners = Identity::query()
            ->where('corporation_id', $corporation->id)
            ->where('address_type', AddressType::Email)
            ->whereIn('value', $emails)
            ->whereHas('customer', fn ($query) => $query->named())
            ->with('customer')
            ->get()
            ->keyBy('value');

        $seen = [];
        $resolved = [];

        foreach ($rows as $row) {
            $address = $this->text($row['address'] ?? null);
            $result = $this->resolveOne($row, $address, $customers, $owners);

            if ($result['status'] !== 'invalid') {
                $key = ($result['customer'] !== null ? 'customer:'.$result['customer']->id : 'email:'.$result['row']['email'])
                    .'|'.$this->addressKey($address);

                if (isset($seen[$key])) {
                    $result['status'] = 'duplicate';
                }
                $seen[$key] = true;
            }

            $resolved[] = $result;
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<string, Identity>  $owners
     * @return array{status: string, row: array{customer_id: ?int, identity_id: ?int, name: ?string, email: ?string, address: ?string}, customer: ?Customer, errors: list<string>}
     */
    private function resolveOne(array $row, ?string $address, $customers, $owners): array
    {
        $empty = ['customer_id' => null, 'identity_id' => null, 'name' => null, 'email' => null, 'address' => $address];

        if (filled($row['customer_id'] ?? null)) {
            $customer = $customers->get((int) $row['customer_id']);

            return $customer === null
                ? ['status' => 'invalid', 'row' => $empty, 'customer' => null, 'errors' => ['customer_id']]
                : ['status' => 'customer', 'row' => ['customer_id' => $customer->id] + $empty, 'customer' => $customer, 'errors' => []];
        }

        $name = $this->text($row['name'] ?? null);
        $email = $this->text($row['email'] ?? null);
        $errors = [];

        if ($email === null || ! EmailAddress::isValid($email)) {
            $errors[] = 'email';
        }
        if ($name === null) {
            $errors[] = 'name';
        }
        if ($address === null) {
            $errors[] = 'address';
        }

        if ($errors !== []) {
            return ['status' => 'invalid', 'row' => ['name' => $name, 'email' => $email] + $empty, 'customer' => null, 'errors' => $errors];
        }

        $email = EmailAddress::normalize($email);
        $owner = $owners->get($email);

        if ($owner !== null) {
            return [
                'status' => 'existing',
                'row' => ['customer_id' => $owner->customer_id, 'identity_id' => $owner->id, 'email' => $email] + $empty,
                'customer' => $owner->customer,
                'errors' => [],
            ];
        }

        return ['status' => 'new', 'row' => ['name' => $name, 'email' => $email] + $empty, 'customer' => null, 'errors' => []];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }

    /**
     * "Vestergade 4, 2. tv" and "vestergade 4,  2. TV" are one address.
     */
    private function addressKey(?string $address): string
    {
        return mb_strtolower($address ?? '');
    }
}
