<?php

namespace App\Broadcasts;

use App\Enums\AddressType;
use App\Enums\BroadcastRecipientStatus;
use App\Models\BroadcastRecipient;
use App\Models\CaseFile;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who an udsendelse reaches: the customers and open sager somebody picked
 * from a list, in any mix. A recipient is always a person; a sag picked is
 * that person, about that sag — so a customer with two picked sager gets
 * two messages, each linked to its sag. Frozen as rows when added.
 *
 * A row whose person has no email address is kept and marked skipped, so
 * the preview can say who will not get it instead of quietly leaving them
 * out.
 */
class RecipientResolver
{
    /**
     * Rows for the picked ids, leaving out any already on the list — the
     * same customer (without a sag), or the same sag.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $caseFileIds
     * @param  Collection<int, BroadcastRecipient>|null  $existing
     * @return Collection<int, array{customer_id: int, case_file_id: int|null, identity_id: int|null, status: BroadcastRecipientStatus}>
     *
     * @throws ValidationException when an id is not one the firm can send to
     */
    public function rows(Corporation $corporation, array $customerIds, array $caseFileIds, ?Collection $existing = null): Collection
    {
        $customers = $this->customers($corporation, $customerIds);
        $caseFiles = $this->caseFiles($corporation, $caseFileIds);

        if ($customers->count() !== count(array_unique($customerIds)) || $caseFiles->count() !== count(array_unique($caseFileIds))) {
            throw ValidationException::withMessages(['ids' => __('broadcasts.recipients_unknown')]);
        }

        $onList = ($existing ?? collect())->map(fn ($row) => $row->case_file_id === null ? "c{$row->customer_id}" : "s{$row->case_file_id}");

        return $customers->map(fn (Customer $customer) => ["c{$customer->id}", $customer, null])
            ->concat($caseFiles->map(fn (CaseFile $caseFile) => ["s{$caseFile->id}", $caseFile->customer, $caseFile]))
            ->reject(fn (array $pick) => $onList->contains($pick[0]))
            ->map(function (array $pick) {
                [, $customer, $caseFile] = $pick;
                $identity = $this->emailOf($customer);

                return [
                    'customer_id' => $customer->id,
                    'case_file_id' => $caseFile?->id,
                    'identity_id' => $identity?->id,
                    'status' => $identity === null ? BroadcastRecipientStatus::Skipped : BroadcastRecipientStatus::Pending,
                ];
            })->values();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Customer>
     */
    private function customers(Corporation $corporation, array $ids): Collection
    {
        return $corporation->customers()
            ->whereKey($ids)
            ->with('identities')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Open sager only: a closed one is finished work, and writing to its
     * customer about it would be a surprise.
     *
     * @param  list<int>  $ids
     * @return Collection<int, CaseFile>
     */
    private function caseFiles(Corporation $corporation, array $ids): Collection
    {
        return $corporation->caseFiles()
            ->whereKey($ids)
            ->open()
            ->whereHas('customer')
            ->with('customer.identities')
            ->orderBy('title')
            ->orderBy('id')
            ->get();
    }

    /**
     * The address the email goes to: their first email address. Picked the
     * same way for every row, so a person on two rows is written to at one
     * address.
     */
    private function emailOf(Customer $customer): ?Identity
    {
        return $customer->identities
            ->where('address_type', AddressType::Email)
            ->sortBy('id')
            ->first();
    }
}
