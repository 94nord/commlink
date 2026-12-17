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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Udsendelser (docs/cases-plan.md, slice 5): pick a tag and a side, look at
 * the frozen list, write the message, send. A draft can be edited, have rows
 * removed, or be thrown away; a sent one is a record.
 */
class BroadcastController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $broadcasts = $request->user()->corporation->broadcasts()
            ->with('user:id,name')
            ->withCount([
                'recipients as recipients_count' => fn ($q) => $q->where('status', '!=', BroadcastRecipientStatus::Skipped),
                'recipients as sent_count' => fn ($q) => $q->where('status', BroadcastRecipientStatus::Sent),
                'recipients as failed_count' => fn ($q) => $q->where('status', BroadcastRecipientStatus::Failed),
                'recipients as replied_count' => fn ($q) => $q->whereNotNull('replied_at'),
            ])
            // Drafts first — they are unfinished business — then newest.
            ->orderByRaw('sent_at is not null')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'broadcasts' => $broadcasts->map(fn (Broadcast $broadcast) => $this->summary($broadcast) + [
                'counts' => [
                    'recipients' => $broadcast->recipients_count,
                    'sent' => $broadcast->sent_count,
                    'failed' => $broadcast->failed_count,
                    'replied' => $broadcast->replied_count,
                ],
            ]),
        ]);
    }

    /**
     * A draft for a tag and a side, with its recipients worked out now and
     * frozen (decision 18).
     */
    public function store(Request $request, RecipientResolver $resolver): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $validated = $request->validate([
            'tag_id' => ['required', 'integer', Rule::exists('tags', 'id')->where('corporation_id', $corporation->id)],
            'audience' => ['required', Rule::enum(BroadcastAudience::class)],
        ]);

        $tag = $corporation->tags()->with('project')->findOrFail($validated['tag_id']);

        if ($tag->project?->isArchived()) {
            throw ValidationException::withMessages(['tag_id' => __('broadcasts.tag_archived')]);
        }

        $audience = BroadcastAudience::from($validated['audience']);

        $broadcast = DB::transaction(function () use ($request, $corporation, $tag, $audience, $resolver) {
            $broadcast = $corporation->broadcasts()->create([
                'user_id' => $request->user()->id,
                'audience' => $audience,
                'tag_id' => $tag->id,
                'tag_name' => $tag->project ? "{$tag->project->name} / {$tag->name}" : $tag->name,
            ]);

            $broadcast->recipients()->createMany($resolver->rows($corporation, $tag, $audience)->all());

            EventRecorder::record($corporation, 'broadcast.created', subject: $broadcast, actor: $request->user());

            return $broadcast;
        });

        return response()->json(['broadcast' => $this->detail($broadcast, $resolver)], 201);
    }

    public function show(Request $request, int $broadcast, RecipientResolver $resolver): JsonResponse
    {
        return response()->json(['broadcast' => $this->detail($this->find($request, $broadcast), $resolver)]);
    }

    public function update(Request $request, int $broadcast, HtmlSanitizer $sanitizer, RecipientResolver $resolver): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);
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

        // Saved as the sender types, so not an event each time: what was
        // sent is recorded when it is sent.
        $broadcast->update($validated);

        return response()->json(['broadcast' => $this->detail($broadcast, $resolver)]);
    }

    /**
     * Take a row off the list before sending — a person who should not get
     * this one (decision 18).
     */
    public function removeRecipient(Request $request, int $broadcast, int $recipient, RecipientResolver $resolver): JsonResponse
    {
        $broadcast = $this->draft($request, $broadcast);
        $broadcast->recipients()->findOrFail($recipient)->delete();

        return response()->json(['broadcast' => $this->detail($broadcast, $resolver)]);
    }

    public function send(Request $request, int $broadcast, SendBroadcast $send, RecipientResolver $resolver): JsonResponse
    {
        $broadcast = $send->handle($this->find($request, $broadcast), $request->user());

        return response()->json(['broadcast' => $this->detail($broadcast->fresh(), $resolver)]);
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
    private function detail(Broadcast $broadcast, RecipientResolver $resolver): array
    {
        $broadcast->load(['user:id,name', 'recipients.customer.conversation', 'recipients.caseFile', 'recipients.identity', 'recipients.message:id,thread_id']);
        $recipients = $broadcast->recipients->sortBy('id')->values();

        // "3 kunder får 2 beskeder" — people on more than one row.
        $perCustomer = $recipients->where('status', '!=', BroadcastRecipientStatus::Skipped)->countBy('customer_id');
        $doubled = $perCustomer->filter(fn (int $count) => $count > 1);

        $renderer = app(BroadcastRenderer::class);

        return $this->summary($broadcast) + [
            'bodyHtml' => $broadcast->body_html,
            'placeholders' => $renderer->placeholders($broadcast->audience),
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
            // Only worth saying while this side has nobody: "14 sager har
            // tagget — send til sagerne i stedet?" (decision 18).
            'otherSide' => ! $broadcast->isSent() && $recipients->isEmpty() && $broadcast->tag !== null
                ? ['audience' => $broadcast->audience->other()->value, 'count' => $resolver->countOn($broadcast->corporation, $broadcast->tag, $broadcast->audience->other())]
                : null,
        ];
    }
}
