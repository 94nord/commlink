<?php

namespace App\Broadcasts;

use App\Enums\AddressType;
use App\Enums\BroadcastAudience;
use App\Enums\BroadcastRecipientStatus;
use App\Models\CaseFile;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Tag;
use Illuminate\Support\Collection;

/**
 * Who an udsendelse reaches (docs/cases-plan.md, decisions 17 and 18):
 * everyone carrying the tag on the chosen side — customers, or open sager —
 * as rows, frozen when the draft is made.
 *
 * A row whose person has no email address is kept and marked skipped, so
 * the preview can say who will not get it instead of quietly leaving them
 * out.
 */
class RecipientResolver
{
    /**
     * @return Collection<int, array{customer_id: int, case_file_id: int|null, identity_id: int|null, status: BroadcastRecipientStatus}>
     */
    public function rows(Corporation $corporation, Tag $tag, BroadcastAudience $audience): Collection
    {
        $pairs = $audience === BroadcastAudience::Customers
            ? $this->customers($corporation, $tag)->map(fn (Customer $customer) => [$customer, null])
            : $this->caseFiles($corporation, $tag)->map(fn (CaseFile $caseFile) => [$caseFile->customer, $caseFile]);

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
     * How many the other side would reach — for "14 sager har tagget —
     * send til sagerne i stedet?".
     */
    public function countOn(Corporation $corporation, Tag $tag, BroadcastAudience $audience): int
    {
        return $audience === BroadcastAudience::Customers
            ? $this->customers($corporation, $tag)->count()
            : $this->caseFiles($corporation, $tag)->count();
    }

    /**
     * @return Collection<int, Customer>
     */
    private function customers(Corporation $corporation, Tag $tag): Collection
    {
        return $corporation->customers()
            ->withAllTags([$tag->id])
            ->with('identities')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Open sager only: a closed one is finished work, and writing to its
     * customer about it would be a surprise.
     *
     * @return Collection<int, CaseFile>
     */
    private function caseFiles(Corporation $corporation, Tag $tag): Collection
    {
        return $corporation->caseFiles()
            ->open()
            ->whereHas('customer')
            ->withAllTags([$tag->id])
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
