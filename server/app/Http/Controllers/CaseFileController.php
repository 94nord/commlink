<?php

namespace App\Http\Controllers;

use App\Enums\CaseFileStatus;
use App\Enums\MessageDirection;
use App\Http\Requests\StoreCaseFileRequest;
use App\Http\Requests\UpdateCaseFileRequest;
use App\Models\CaseFile;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Project;
use App\Models\Thread;
use App\Support\EventRecorder;
use App\Support\TableQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sager (docs/cases-plan.md, slice 1). A sag is one piece of work for one
 * customer, open or closed.
 */
class CaseFileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sortable = [
            'title' => 'case_files.title',
            'reference' => 'case_files.reference',
            'customer' => fn ($query, string $dir) => $query->orderBy(
                Customer::select('name')->whereColumn('customers.id', 'case_files.customer_id'),
                $dir,
            ),
            'project' => fn ($query, string $dir) => $query->orderBy(
                Project::select('name')->whereColumn('projects.id', 'case_files.project_id'),
                $dir,
            ),
            'updated' => 'case_files.updated_at',
        ];
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'closed', 'all'])],
            'customer_id' => ['nullable', 'integer'],
            'project' => ['nullable', 'integer'],
            'tag' => ['nullable', 'array'],
            'tag.*' => ['integer'],
            ...TableQuery::rules(array_keys($sortable)),
        ]);

        $status = $request->query('status', 'open');

        // Everything but the status, so the table's views can be counted
        // over the same rows.
        $base = fn () => $request->user()->corporation->caseFiles()
            // An erased customer's sager are scrubbed and closed; they are
            // history, not work, and the soft-deleted customer hides them.
            ->whereHas('customer')
            ->when($request->filled('customer_id'), fn ($query) => $query->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('project'), fn ($query) => $query->where('project_id', $request->integer('project')))
            // Every tag asked for, never inherited from the customer.
            ->when($request->filled('tag'), fn ($query) => $query->withAllTags(array_map('intval', (array) $request->query('tag'))))
            ->when($validated['q'] ?? null, fn ($query, $term) => TableQuery::search($query, $term, [
                'case_files.title',
                'case_files.reference',
                'case_files.address',
                fn ($q, string $like) => $q->whereHas('customer', fn ($customer) => $customer
                    ->whereRaw('lower(customers.name) like ? escape ?', [$like, '\\'])),
            ]));

        $query = $base()
            ->with(['customer', 'project', 'tags.project'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status));

        if (TableQuery::wanted($request)) {
            TableQuery::sort($query, $validated, $sortable, ['updated', 'desc']);
            $counts = $base()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

            return TableQuery::page($query, fn (CaseFile $caseFile) => $this->present($caseFile), [
                'counts' => [
                    'open' => (int) ($counts['open'] ?? 0),
                    'closed' => (int) ($counts['closed'] ?? 0),
                    'all' => (int) $counts->sum(),
                ],
            ]);
        }

        $caseFiles = $query->latest('updated_at')->latest('id')->get();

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
                'project_id' => $request->validated('project_id'),
                'status' => CaseFileStatus::Open,
            ]);

            EventRecorder::record($corporation, 'case_file.created', subject: $caseFile);

            return $caseFile;
        });

        return response()->json(['caseFile' => $this->present($caseFile->load(['customer', 'project', 'tags.project']))], 201);
    }

    public function update(UpdateCaseFileRequest $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);

        DB::transaction(function () use ($caseFile, $request) {
            $caseFile->update($request->safe()->only(['title', 'reference', 'address', 'project_id']));

            EventRecorder::record($caseFile->corporation, 'case_file.updated', subject: $caseFile);
        });

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'project', 'tags.project']))]);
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

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'project', 'tags.project']))]);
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

        return response()->json(['caseFile' => $this->present($caseFile->fresh(['customer', 'project', 'tags.project']))]);
    }

    public function destroy(Request $request, int $caseFile): Response
    {
        $caseFile = $this->find($request, $caseFile);

        // Deleting would quietly unlink history; a sag that messages are
        // about is closed instead (docs/cases-plan.md, data model).
        if ($caseFile->messages()->exists()) {
            throw ValidationException::withMessages([
                'caseFile' => __('A case that messages are about cannot be deleted. Close it instead.'),
            ]);
        }

        DB::transaction(function () use ($caseFile) {
            EventRecorder::record($caseFile->corporation, 'case_file.deleted', subject: $caseFile);

            $caseFile->delete();
        });

        return response()->noContent();
    }

    /**
     * What has been said about the sag, one row per thread rather than per
     * message: a thread linked to the sag, or one holding messages sent
     * about it. Each row says who wrote last about the sag — the firm or the
     * customer — so the sag shows who is waiting, and links into the inbox
     * narrowed to that thread.
     */
    public function messages(Request $request, int $caseFile): JsonResponse
    {
        $caseFile = $this->find($request, $caseFile);
        $conversationId = $caseFile->customer->conversation?->id;

        $messages = $caseFile->messages()
            ->with('user:id,name')
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get();

        // Threads linked to the sag count even before anything is said in them.
        $threadIds = $messages->pluck('thread_id')->filter()
            ->merge(Thread::query()->where('case_file_id', $caseFile->id)->pluck('id'))
            ->unique()->values();
        $threads = Thread::query()
            ->whereKey($threadIds)
            ->with('identity')
            ->withCount('messages')
            ->get()
            ->keyBy('id');
        // A thread since deleted leaves its messages with the sag, threadless.
        $threadIds = $threadIds->filter(fn ($id) => $threads->has($id))->values();
        $loose = $messages->reject(fn (Message $message) => $threads->has($message->thread_id))->values();

        $rows = $threadIds
            ->map(fn ($threadId) => $this->threadRow($threads[$threadId], $messages->where('thread_id', $threadId)->values(), $caseFile, $conversationId))
            // Lines that belong to no thread (a delivery failure, say) still
            // belong to the sag.
            ->when($loose->isNotEmpty(), fn ($rows) => $rows->push($this->threadRow(null, $loose, $caseFile, $conversationId)))
            ->sortByDesc(fn (array $row) => $row['lastAt'] ?? '')
            ->values();

        return response()->json([
            // Where "Send message" goes: the person's conversation, or none
            // yet — then the first message starts it.
            'conversationId' => $conversationId,
            'summary' => [
                'threads' => $rows->count(),
                'messages' => $messages->count(),
                'lastContactAt' => $messages->last()?->sent_at?->toIso8601String(),
                'awaitingUs' => $rows->where('awaiting', 'us')->count(),
            ],
            'threads' => $rows,
        ]);
    }

    /**
     * @param  Collection<int, Message>  $messages  the thread's messages about the sag, oldest first
     * @return array<string, mixed>
     */
    private function threadRow(?Thread $thread, $messages, CaseFile $caseFile, ?int $conversationId): array
    {
        $last = $messages->last();
        // An auto-reply is not the customer answering.
        $lastSaid = $messages->reject(fn (Message $message) => $message->automatic)->last();

        return [
            'id' => $thread?->id,
            'conversationId' => $last?->conversation_id ?? $conversationId,
            'addressType' => $thread?->identity?->address_type->value,
            'address' => $thread?->identity?->value,
            'subject' => $thread?->subject,
            'channel' => $last?->channel?->value,
            // Linked as a whole, or only some of its messages are about the sag.
            'linked' => $thread !== null && $thread->case_file_id === $caseFile->id,
            'messageCount' => $messages->count(),
            'threadMessageCount' => $thread === null ? $messages->count() : (int) $thread->messages_count,
            'firstAt' => $messages->first()?->sent_at?->toIso8601String(),
            'lastAt' => $last?->sent_at?->toIso8601String(),
            'awaiting' => $lastSaid === null ? null : ($lastSaid->direction === MessageDirection::Inbound ? 'us' : 'customer'),
            'last' => $last === null ? null : [
                'direction' => $last->direction->value,
                'body' => $last->body,
                'author' => $last->user?->name,
                'sentAt' => $last->sent_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * Tenant-scoped, and only sager whose customer is still live.
     */
    private function find(Request $request, int $id): CaseFile
    {
        return $request->user()->corporation->caseFiles()
            ->whereHas('customer')
            ->with(['customer', 'project', 'tags.project'])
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
            'project' => $caseFile->project === null ? null : [
                'id' => $caseFile->project->id,
                'name' => $caseFile->project->name,
                'archivedAt' => $caseFile->project->archived_at?->toIso8601String(),
            ],
            'tags' => $caseFile->presentTags(),
        ];
    }
}
