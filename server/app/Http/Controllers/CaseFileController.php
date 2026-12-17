<?php

namespace App\Http\Controllers;

use App\Enums\CaseFileStatus;
use App\Http\Requests\StoreCaseFileRequest;
use App\Http\Requests\UpdateCaseFileRequest;
use App\Models\CaseFile;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sager (docs/cases-plan.md, slice 1). A sag is one piece of work for one
 * customer, open or closed.
 */
class CaseFileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['open', 'closed', 'all'])],
            'customer_id' => ['nullable', 'integer'],
            'tag' => ['nullable', 'array'],
            'tag.*' => ['integer'],
        ]);

        $status = $request->query('status', 'open');

        $caseFiles = $request->user()->corporation->caseFiles()
            // An erased customer's sager are scrubbed and closed; they are
            // history, not work, and the soft-deleted customer hides them.
            ->whereHas('customer')
            ->with(['customer', 'tags.project'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($request->filled('customer_id'), fn ($query) => $query->where('customer_id', $request->integer('customer_id')))
            // Every tag asked for, never inherited from the customer.
            ->when($request->filled('tag'), fn ($query) => $query->withAllTags(array_map('intval', (array) $request->query('tag'))))
            ->latest('updated_at')
            ->latest('id')
            ->get();

        return response()->json([
            'caseFiles' => $caseFiles->map(fn (CaseFile $caseFile) => $this->present($caseFile)),
        ]);
    }

    public function show(Request $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);

        return response()->json(['caseFile' => $this->present($caseFile)]);
    }

    public function store(StoreCaseFileRequest $request): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $customer = $corporation->customers()->findOrFail($request->validated('customer_id'));

        $caseFile = DB::transaction(function () use ($corporation, $customer, $request) {
            $caseFile = $corporation->caseFiles()->create([
                'customer_id' => $customer->id,
                'title' => $request->validated('title'),
                'reference' => $request->validated('reference'),
                'address' => $request->validated('address'),
                'status' => CaseFileStatus::Open,
            ]);

            EventRecorder::record($corporation, 'case_file.created', subject: $caseFile);

            return $caseFile;
        });

        return response()->json(['caseFile' => $this->present($caseFile->load(['customer', 'tags.project']))], 201);
    }

    public function update(UpdateCaseFileRequest $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);

        DB::transaction(function () use ($caseFile, $request) {
            $caseFile->update($request->safe()->only(['title', 'reference', 'address']));

            EventRecorder::record($caseFile->corporation, 'case_file.updated', subject: $caseFile);
        });

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'tags.project']))]);
    }

    public function close(Request $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);

        if ($caseFile->isOpen()) {
            DB::transaction(function () use ($caseFile) {
                $caseFile->update(['status' => CaseFileStatus::Closed, 'closed_at' => now()]);

                EventRecorder::record($caseFile->corporation, 'case_file.closed', subject: $caseFile);
            });
        }

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'tags.project']))]);
    }

    public function reopen(Request $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);

        if (! $caseFile->isOpen()) {
            DB::transaction(function () use ($caseFile) {
                $caseFile->update(['status' => CaseFileStatus::Open, 'closed_at' => null]);

                EventRecorder::record($caseFile->corporation, 'case_file.reopened', subject: $caseFile);
            });
        }

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'tags.project']))]);
    }

    public function destroy(Request $request, int $caseFile): Response
    {
        $caseFile = $this->find($request, $caseFile);

        DB::transaction(function () use ($caseFile) {
            EventRecorder::record($caseFile->corporation, 'case_file.deleted', subject: $caseFile);

            $caseFile->delete();
        });

        return response()->noContent();
    }

    /**
     * Tenant-scoped, and only sager whose customer is still live.
     */
    private function find(Request $request, int $id): CaseFile
    {
        return $request->user()->corporation->caseFiles()
            ->whereHas('customer')
            ->with(['customer', 'tags.project'])
            ->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CaseFile $caseFile): array
    {
        return [
            'id' => $caseFile->id,
            'title' => $caseFile->title,
            'reference' => $caseFile->reference,
            'address' => $caseFile->address,
            'status' => $caseFile->status->value,
            'closedAt' => $caseFile->closed_at?->toIso8601String(),
            'createdAt' => $caseFile->created_at?->toIso8601String(),
            'updatedAt' => $caseFile->updated_at?->toIso8601String(),
            'customer' => [
                'id' => $caseFile->customer->id,
                'name' => $caseFile->customer->display_name,
            ],
            'tags' => $caseFile->presentTags(),
        ];
    }
}
