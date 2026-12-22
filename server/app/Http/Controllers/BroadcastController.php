<?php

namespace App\Http\Controllers;

use App\Broadcasts\BroadcastRenderer;
use App\Broadcasts\RecipientResolver;
use App\Broadcasts\SendBroadcast;
use App\Enums\BroadcastAudience;
use App\Enums\BroadcastRecipientStatus;
use App\Inbox\Support\HtmlSanitizer;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Support\EventRecorder;
use App\Support\TableQuery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Udsendelser (docs/cases-plan.md, slice 5): pick customers and sager from a
 * filterable list, look at the frozen list, write the message, send. A draft can be edited, have rows
 * removed, or be thrown away; a sent one is a record.
 */
class BroadcastController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sortable = [
            'subject' => 'broadcasts.subject',
            // Drafts first — they are unfinished business — then newest.
            'sent' => fn ($query, string $dir) => $query
                ->orderByRaw('broadcasts.sent_at is not null '.($dir === 'desc' ? 'asc' : 'desc'))
                ->orderBy('broadcasts.sent_at', $dir),
        ];
        $validated = $request->validate([
            // The list's tabs: everything, drafts not yet sent, or sent.
            'status' => ['nullable', Rule::in(['all', 'draft', 'sent'])],
            ...TableQuery::rules(array_keys($sortable)),
        ]);
        $status = $validated['status'] ?? 'all';

        // Everything but the tab, so the tabs can be counted over the same
        // search.
        $base = fn () => tap(
            $request->user()->corporation->broadcasts(),
            fn ($query) => TableQuery::search($query, $validated['q'] ?? null, ['broadcasts.subject', 'broadcasts.tag_name']),
        );

        $query = $base()
            ->when($status === 'draft', fn ($query) => $query->whereNull('sent_at'))
            ->when($status === 'sent', fn ($query) => $query->whereNotNull('sent_at'))
            ->with('user:id,name')
            ->withCount([
                'recipients as recipients_count' => fn ($q) => $q->where('status', '!=', BroadcastRecipientStatus::Skipped),
                'recipients as sent_count' => fn ($q) => $q->where('status', BroadcastRecipientStatus::Sent),
                'recipients as failed_count' => fn ($q) => $q->where('status', BroadcastRecipientStatus::Failed),
                'recipients as replied_count' => fn ($q) => $q->whereNotNull('replied_at'),
            ]);
        TableQuery::sort($query, $validated, $sortable, ['sent', 'desc']);

        $present = fn (Broadcast $broadcast) => $this->summary($broadcast) + [
            'counts' => [
                'recipients' => $broadcast->recipients_count,
                'sent' => $broadcast->sent_count,
                'failed' => $broadcast->failed_count,
                'replied' => $broadcast->replied_count,
            ],
        ];

        if (TableQuery::wanted($request)) {
            $drafts = $base()->whereNull('sent_at')->count();
            $all = $base()->count();

            return TableQuery::page($query, $present, [
                'counts' => ['all' => $all, 'draft' => $drafts, 'sent' => $all - $drafts],
            ]);
        }

        return response()->json(['broadcasts' => $query->get()->map($present)]);
    }

    /**
     * The list a broadcast to these picks would have, with nothing saved:
     * what the new broadcast page shows until somebody saves or sends.
     */
    public function preview(Request $request, RecipientResolver $resolver): JsonResponse
    {
        [$customerIds, $caseFileIds] = $this->picks($request, required: false);
        $rows = $resolver->rows($request->user()->corporation, $customerIds, $caseFileIds);
        $recipients = (new BroadcastRecipient)->newCollection($rows->map(fn (array $row) => new BroadcastRecipient($row))->all());

        return response()->json(['preview' => [
            'audience' => BroadcastAudience::ofRows($recipients->count(), $recipients->whereNotNull('case_file_id')->count())->value,
        ] + $this->recipientList($recipients)]);
    }

    /**
     * A broadcast from the customers and open sager picked on the new
     * broadcast page, in any mix, and the message written to them, with its
     * recipients frozen now (decision 18). A draft, or with `send` sent at
     * once — in one transaction, so one that cannot be sent leaves no draft
     * nobody asked for.
     */
    public function store(Request $request, RecipientResolver $resolver, HtmlSanitizer $sanitizer, SendBroadcast $send): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $message = $this->message($request, $sanitizer);
        $sending = $request->validate(['send' => ['sometimes', 'boolean']])['send'] ?? false;
        // Words worth keeping can be saved with everybody taken off again.
        $blank = trim(($message['subject'] ?? '').strip_tags($message['body_html'] ?? '')) === '';
        [$customerIds, $caseFileIds] = $this->picks($request, required: $blank);
        $rows = $resolver->rows($corporation, $customerIds, $caseFileIds);

        $broadcast = DB::transaction(function () use ($request, $corporation, $rows, $message, $sending, $send) {
            $broadcast = $corporation->broadcasts()->create([
                'user_id' => $request->user()->id,
                'audience' => BroadcastAudience::Customers,
                ...$message,
            ]);

            $broadcast->recipients()->createMany($rows->all());
            $broadcast->syncAudience();

            EventRecorder::record($corporation, 'broadcast.created', subject: $broadcast, actor: $request->user(), payload: [
                'recipients' => $rows->count(),
            ]);

            return $sending ? $send->handle($broadcast, $request->user()) : $broadcast;
        });

        return response()->json(['broadcast' => $this->detail($broadcast->fresh())], 201);
    }

    /**
     * More people on a draft, picked from the same list; anyone already on
     * it is left as they are.
     */
    public function addRecipients(Request $request, int $broadcast, RecipientResolver $resolver): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);
        [$customerIds, $caseFileIds] = $this->picks($request);
        $rows = $resolver->rows($broadcast->corporation, $customerIds, $caseFileIds, $broadcast->recipients()->get());

        DB::transaction(function () use ($broadcast, $rows) {
            $broadcast->recipients()->createMany($rows->all());
            $broadcast->syncAudience();
        });

        return response()->json(['broadcast' => $this->detail($broadcast)]);
    }

    /**
     * @return array{0: list<int>, 1: list<int>}
     */
    private function picks(Request $request, bool $required = true): array
    {
        $validated = $request->validate([
            'customer_ids' => ['array', 'max:2000'],
            'customer_ids.*' => ['integer', 'distinct'],
            'case_file_ids' => ['array', 'max:2000'],
            'case_file_ids.*' => ['integer', 'distinct'],
        ]);

        $customerIds = array_map('intval', $validated['customer_ids'] ?? []);
        $caseFileIds = array_map('intval', $validated['case_file_ids'] ?? []);

        if ($required && $customerIds === [] && $caseFileIds === []) {
            throw ValidationException::withMessages(['ids' => __('broadcasts.nobody_picked')]);
        }

        return [$customerIds, $caseFileIds];
    }

    public function show(Request $request, int $broadcast): JsonResponse
    {
        return response()->json(['broadcast' => $this->detail($this->find($request, $broadcast))]);
    }

    public function update(Request $request, int $broadcast, HtmlSanitizer $sanitizer): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);

        // Not an event each time: what was sent is recorded when it is sent.
        $broadcast->update($this->message($request, $sanitizer));

        return response()->json(['broadcast' => $this->detail($broadcast)]);
    }

    /**
     * The subject and body in the request, ready to store; only the ones it
     * carries.
     *
     * @return array{subject?: string, body_html?: string|null}
     */
    private function message(Request $request, HtmlSanitizer $sanitizer): array
    {
        $validated = $request->validate([
            // Nullable: a cleared field arrives as null, and a draft may be
            // half-written. Sending is what insists on a subject.
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_html' => ['sometimes', 'nullable', 'string'],
        ]);

        if (array_key_exists('subject', $validated)) {
            $validated['subject'] = (string) $validated['subject'];
        }

        if (array_key_exists('body_html', $validated)) {
            $validated['body_html'] = $validated['body_html'] === null ? null : $sanitizer->sanitize($validated['body_html']);
        }

        return $validated;
    }

    /**
     * Take a row off the list before sending — a person who should not get
     * this one (decision 18).
     */
    public function removeRecipient(Request $request, int $broadcast, int $recipient): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);
        $broadcast->recipients()->findOrFail($recipient)->delete();
        $broadcast->syncAudience();

        return response()->json(['broadcast' => $this->detail($broadcast)]);
    }

    public function send(Request $request, int $broadcast, SendBroadcast $send): JsonResponse
    {
        $broadcast = $send->handle($this->find($request, $broadcast), $request->user());

        return response()->json(['broadcast' => $this->detail($broadcast->fresh())]);
    }

    public function destroy(Request $request, int $broadcast): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);

        DB::transaction(function () use ($broadcast, $request) {
            EventRecorder::record($broadcast->corporation, 'broadcast.deleted', subject: $broadcast, actor: $request->user());
            $broadcast->delete();
        });

        return response()->json(null, 204);
    }

    private function find(Request $request, int $id): Broadcast
    {
        return $request->user()->corporation->broadcasts()->findOrFail($id);
    }

    private function draft(Request $request, int $id): Broadcast
    {
        $broadcast = $this->find($request, $id);

        if ($broadcast->isSent()) {
            throw ValidationException::withMessages(['broadcast' => __('broadcasts.already_sent')]);
        }

        return $broadcast;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Broadcast $broadcast): array
    {
        return [
            'id' => $broadcast->id,
            'audience' => $broadcast->audience->value,
            'tagId' => $broadcast->tag_id,
            'tagName' => $broadcast->tag_name,
            'subject' => $broadcast->subject,
            'sentAt' => $broadcast->sent_at?->toIso8601String(),
            'createdAt' => $broadcast->created_at?->toIso8601String(),
            'author' => $broadcast->user?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Broadcast $broadcast): array
    {
        $broadcast->load(['user:id,name', 'recipients']);

        return $this->summary($broadcast)
            + ['bodyHtml' => $broadcast->body_html]
            + $this->recipientList($broadcast->recipients->sortBy('id')->values());
    }

    /**
     * The rows of a broadcast, saved or not, and what they mean for the
     * message.
     *
     * @param  Collection<int, BroadcastRecipient>  $recipients
     * @return array<string, mixed>
     */
    private function recipientList(Collection $recipients): array
    {
        $recipients->load(['customer.conversation', 'caseFile', 'identity', 'message:id,thread_id']);

        // "3 kunder får 2 beskeder" — people on more than one row.
        $perCustomer = $recipients->where('status', '!=', BroadcastRecipientStatus::Skipped)->countBy('customer_id');
        $doubled = $perCustomer->filter(fn (int $count) => $count > 1);

        $renderer = app(BroadcastRenderer::class);

        return [
            'placeholders' => $renderer->placeholders($recipients),
            'recipients' => $recipients->map(fn (BroadcastRecipient $recipient) => [
                'id' => $recipient->id,
                'status' => $recipient->status->value,
                'customer' => ['id' => $recipient->customer_id, 'name' => $recipient->customer?->display_name],
                'caseFile' => $recipient->caseFile ? [
                    'id' => $recipient->caseFile->id,
                    'title' => $recipient->caseFile->title,
                    'reference' => $recipient->caseFile->reference,
                ] : null,
                'address' => $recipient->identity?->value,
                'failure' => $recipient->failure,
                'sentAt' => $recipient->sent_at?->toIso8601String(),
                'repliedAt' => $recipient->replied_at?->toIso8601String(),
                // Where clicking the row goes: their conversation, at the
                // thread this email started.
                'conversationId' => $recipient->customer?->conversation?->id,
                'threadId' => $recipient->message?->thread_id,
            ]),
            'doubled' => ['customers' => $doubled->count(), 'max' => $doubled->max() ?? 0],
            // How many will be sent to about no sag: the people a sag
            // placeholder needs a fallback for.
            'withoutCase' => $recipients->where('status', BroadcastRecipientStatus::Pending)->whereNull('case_file_id')->count(),
        ];
    }
}
