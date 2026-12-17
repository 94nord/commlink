<?php

namespace App\Broadcasts;

use App\Enums\AddressType;
use App\Enums\BroadcastAudience;
use App\Enums\BroadcastRecipientStatus;
use App\Models\CaseFile;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who an udsendelse reaches: the customers, or the open sager, somebody
 * picked from a list — one side per udsendelse, so its placeholders always
 * mean something. Frozen as rows when the draft is made.
 *
 * A row whose person has no email address is kept and marked skipped, so
 * the preview can say who will not get it instead of quietly leaving them
 * out.
 */
class RecipientResolver
{
    /**
     * @param  list<int>  $ids  customer ids, or case file ids, by audience
     * @return Collection<int, array{customer_id: int, case_file_id: int|null, identity_id: int|null, status: BroadcastRecipientStatus}>
     *
     * @throws ValidationException when an id is not one the firm can send to
     */
    public function rows(Corporation $corporation, BroadcastAudience $audience, array $ids): Collection
    {
        $pairs = $audience === BroadcastAudience::Customers
            ? $this->customers($corporation, $ids)->map(fn (Customer $customer) => [$customer, null])
            : $this->caseFiles($corporation, $ids)->map(fn (CaseFile $caseFile) => [$caseFile->customer, $caseFile]);

        if ($pairs->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ids' => __('broadcasts.recipients_unknown')]);
        }

        return $pairs->map(function (array $pair) {
            [$customer, $caseFile] = $pair;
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
