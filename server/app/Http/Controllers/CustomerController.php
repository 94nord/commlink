<?php

namespace App\Http\Controllers;

use App\Enums\AddressType;
use App\Enums\CaseFileStatus;
use App\Enums\CustomerKind;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Inbox\Actions\AddCustomerAddress;
use App\Invitations\Managing\EraseCustomerFromInvitations;
use App\Models\Customer;
use App\Support\EventRecorder;
use App\Support\TableQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Only people somebody has named. The rest are numbers the inbox
        // knows about and the address book has nothing to say about.
        $sortable = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'address' => 'customers.address',
            'created' => 'customers.created_at',
        ];
        $validated = $request->validate([
            'tag' => ['nullable', 'array'],
            'tag.*' => ['integer'],
            ...TableQuery::rules(array_keys($sortable)),
        ]);

        $query = $request->user()->corporation->customers()
            ->named()
            ->with(['identities' => $this->withHistoryFlag(), 'tags.project'])
            // Every tag asked for, on the customer itself — a sag's tags
            // never count for its customer (docs/cases-plan.md, decision 9).
            ->when($request->filled('tag'), fn ($query) => $query->withAllTags(array_map('intval', (array) $request->query('tag'))));

        // The customer table asks for one page at a time; the pickers and
        // dialogs still take the whole list.
        if (TableQuery::wanted($request)) {
            TableQuery::search($query, $validated['q'] ?? null, [
                'customers.name',
                'customers.email',
                'customers.address',
                fn ($q, string $like) => $q->whereHas('identities', fn ($identities) => $identities
                    ->whereRaw('lower(identities.value) like ? escape ?', [$like, '\\'])),
            ]);
            TableQuery::sort($query, $validated, $sortable, ['name', 'asc']);

            return TableQuery::page($query, fn ($customer) => $this->present($customer));
        }

        $customers = $query->orderBy('name')->get();

        return response()->json([
            'customers' => $customers->map(fn ($customer) => $this->present($customer)),
        ]);
    }

    public function show(Request $request, int $customer): JsonResponse
    {
        $customer = $request->user()->corporation->customers()
            ->with(['identities' => $this->withHistoryFlag(), 'tags.project'])
            ->findOrFail($customer);

        return response()->json(['customer' => $this->present($customer)]);
    }

    public function store(StoreCustomerRequest $request, AddCustomerAddress $add): JsonResponse
    {
        $corporation = $request->user()->corporation;

        // One transaction over the person *and* their addresses: an address
        // already held by somebody else refuses the whole thing, and a
        // half-made customer with no way to reach them must not be what is
        // left behind.
        $customer = DB::transaction(function () use ($corporation, $request, $add) {
            $customer = $corporation->customers()->create([
                'kind' => CustomerKind::Person,
                'name' => $request->validated('name'),
                'address' => $request->validated('address'),
            ]);

            EventRecorder::record($corporation, 'customer.created', subject: $customer);

            // A number or a mailbox given at creation is an address like any
            // other, so both become identities rather than columns.
            if (filled($request->validated('phone'))) {
                $add->handle($customer, AddressType::Phone, $request->validated('phone'));
            }

            if (filled($request->validated('email'))) {
                $add->handle($customer, AddressType::Email, $request->validated('email'), errorKey: 'email');
            }

            return $customer;
        });

        return response()->json([
            'customer' => $this->present($customer->fresh(['identities' => $this->withHistoryFlag(), 'tags.project'])),
        ], 201);
    }

    public function update(UpdateCustomerRequest $request, int $customer): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $customer = $corporation->customers()->findOrFail($customer);

        // Only the person's own details. Their addresses are identities
        // with their own endpoints — editing a name must never be able to
        // take a mailbox with it.
        DB::transaction(function () use ($customer, $corporation, $request) {
            $customer->update([
                'name' => $request->validated('name'),
                'address' => $request->validated('address'),
            ]);

            EventRecorder::record($corporation, 'customer.updated', subject: $customer);
        });

        return response()->json([
            'customer' => $this->present($customer->fresh(['identities' => $this->withHistoryFlag(), 'tags.project'])),
        ]);
    }

    /**
     * GDPR erasure — anonymize, keep history. The customer's PII (name and
     * address here, every contact address below) is scrubbed and the row
     * soft-deleted. Their email needs no scrubbing of its own any more: it
     * is an identity like their number, and soft-deleting the identities
     * releases both for reuse (the partial unique index covers live rows
     * only).
     *
     * The person's addresses go with them. What is *not* touched is the
     * message log itself: the bodies, and the from/to pair kept in each
     * message's channel_data, are a record of what the firm actually said
     * and are a separate question — see docs/inbox-plan.md.
     */
    public function destroy(Request $request, int $customer, EraseCustomerFromInvitations $eraseFromInvitations): Response
    {
        $corporation = $request->user()->corporation;
        $customer = $corporation->customers()->findOrFail($customer);

        // Before their identities go: their bookings are cancelled and their
        // invitation rows emptied (decision 32 of docs/invitations-plan.md).
        $eraseFromInvitations->handle($customer, $request->user());

        $customer->update([
            'name' => 'Erased customer',
            'address' => null,
        ]);

        // Their sager stay, so a message that pointed at one still does,
        // but closed and emptied: a title or an address is as personal as
        // the customer's own (docs/cases-plan.md, decided question 2).
        $customer->caseFiles()->update([
            'title' => 'Erased case',
            'reference' => null,
            'address' => null,
            'status' => CaseFileStatus::Closed,
            'closed_at' => now(),
        ]);

        // Their addresses are personal data too, and leaving them behind
        // would strand them on a deleted person — the next text from that
        // number would have nobody to belong to. Releasing them means it
        // arrives as a stranger, which is what it now is.
        // Tags say things about a person too, and an erased one should
        // match no filter and no group send.
        $customer->tags()->detach();
        $customer->caseFiles()->each(fn ($caseFile) => $caseFile->tags()->detach());

        $customer->conversation?->tags()->detach();
        $customer->identities()->delete();
        $customer->conversation?->delete();

        $customer->delete();

        EventRecorder::record($corporation, 'customer.erased', subject: $customer);

        return response()->noContent();
    }

    /**
     * Flags addresses that have carried messages, so the UI can warn that
     * removing one moves history rather than deleting it.
     */
    private function withHistoryFlag(): callable
    {
        return fn ($query) => $query->withExists([
            'threads as has_messages' => fn ($threads) => $threads->whereHas('messages'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'address' => $customer->address,
            'tags' => $customer->presentTags(),
            // Numbers only. Every kind of address is an identity now, so
            // this has to say which kind it wants or the customer's mailbox
            // would turn up in the list of phone numbers.
            'phones' => $customer->identities
                ->where('address_type', AddressType::Phone)
                ->map(fn ($identity) => [
                    'id' => $identity->id,
                    'value' => $identity->value,
                    // Removing an address that carried messages does not
                    // delete them — it moves the address off this person.
                    'hasMessages' => (bool) $identity->has_messages,
                ])
                ->values(),
            // The same shape for mailboxes. `email` above stays a scalar for
            // the callers that only ever want one; this is the list the
            // customer's own page adds to and removes from.
            'emails' => $customer->identities
                ->where('address_type', AddressType::Email)
                ->map(fn ($identity) => [
                    'id' => $identity->id,
                    'value' => $identity->value,
                    'hasMessages' => (bool) $identity->has_messages,
                ])
                ->values(),
        ];
    }
}
