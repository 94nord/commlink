<?php

namespace App\Http\Controllers;

use App\Enums\Channel;
use App\Http\Requests\StoreConversationMessageRequest;
use App\Inbox\Actions\SendOutboundMessage;
use App\Inbox\ChannelRegistry;
use App\Inbox\Support\HtmlSanitizer;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Thread;
use App\Support\EventRecorder;
use App\Tags\AttachTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Replying in a conversation.
 *
 * Which address the reply goes out on is not the writer's decision: it is
 * whichever thread the customer last wrote on, so the answer arrives where
 * they are expecting it. See Conversation::replyThread().
 */
class ConversationMessageController extends Controller
{
    public function __construct(private readonly ChannelRegistry $channels) {}

    public function store(
        StoreConversationMessageRequest $request,
        int $conversation,
        SendOutboundMessage $send,
        AttachTags $attachTags,
    ): JsonResponse {
        $conversation = $request->user()->corporation->conversations()->findOrFail($conversation);

        $thread = $this->targetThread($request, $conversation);

        if ($thread === null) {
            throw ValidationException::withMessages([
                'body' => __('inbox.no_address_to_reply_to'),
            ]);
        }

        $caseFile = $this->caseFile($conversation, $request->validated('caseFileId'));
        // Checked before anything is sent, so a bad tag sends nothing.
        $tags = $attachTags->resolve($conversation->corporation, $request->validated('tagIds') ?? []);

        $message = $send->handle(
            $thread,
            $request->validated('body'),
            $request->user(),
            $request->validated('bodyHtml'),
            $request->boolean('footer'),
            $caseFile,
        );

        $attachTags->handle($conversation, $tags, $request->user());

        return response()->json([
            'message' => [
                'id' => $message->id,
                'channel' => $message->channel->value,
                'direction' => $message->direction->value,
                'body' => $message->body,
                'bodyHtml' => $message->body_html,
                'sentAt' => $message->sent_at,
                'threadId' => $message->thread_id,
                'caseFile' => $caseFile === null ? null : [
                    'id' => $caseFile->id,
                    'title' => $caseFile->title,
                    'reference' => $caseFile->reference,
                ],
                'author' => [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                ],
            ],
        ], 201);
    }

    /**
     * Change or clear the sag a message is about. Moves nothing else: the
     * message stays in its thread and its conversation (docs/cases-plan.md,
     * decision 15).
     */
    public function update(Request $request, int $conversation, int $message): JsonResponse
    {
        $validated = $request->validate(['caseFileId' => ['present', 'nullable', 'integer']]);
        $conversation = $request->user()->corporation->conversations()->findOrFail($conversation);
        $message = $this->conversationMessage($conversation, $message);
        $caseFile = $this->caseFile($conversation, $validated['caseFileId']);

        if ($message->case_file_id !== $caseFile?->id) {
            DB::transaction(function () use ($message, $caseFile, $conversation) {
                $message->update(['case_file_id' => $caseFile?->id]);

                EventRecorder::record($conversation->corporation, 'message.case_linked', subject: $message, payload: [
                    'case_file_id' => $caseFile?->id,
                ]);
            });
        }

        return response()->json([
            'caseFile' => $caseFile === null ? null : [
                'id' => $caseFile->id,
                'title' => $caseFile->title,
                'reference' => $caseFile->reference,
            ],
        ]);
    }

    /**
     * A sag of this conversation's own customer, or null when none was
     * named. Somebody else's sag is refused rather than ignored.
     */
    private function caseFile(Conversation $conversation, ?int $caseFileId): ?CaseFile
    {
        if ($caseFileId === null) {
            return null;
        }

        $caseFile = $conversation->customer?->caseFiles()->find($caseFileId);

        if ($caseFile === null) {
            throw ValidationException::withMessages(['caseFileId' => __('The case does not belong to this customer.')]);
        }

        return $caseFile;
    }

    /**
     * A message of this conversation: on one of its person's threads, or
     * hanging off the conversation itself (an upload, a booking line).
     */
    private function conversationMessage(Conversation $conversation, int $id): Message
    {
        $threadIds = $conversation->customer?->threads()->pluck('threads.id') ?? collect();

        return Message::query()
            ->where(fn ($query) => $query->whereIn('thread_id', $threadIds)->orWhere('conversation_id', $conversation->id))
            ->findOrFail($id);
    }

    /**
     * One email as it was sent or received, for reading in full.
     *
     * The timeline shows only the new words of a reply and folds the firm's
     * footer away; this is the rest. Resolved through the conversation's own
     * person, so another firm's message id answers 404. What was stored
     * before the original was kept falls back to what the timeline shows.
     */
    public function original(Request $request, int $conversation, int $message, HtmlSanitizer $sanitizer): JsonResponse
    {
        $conversation = $request->user()->corporation->conversations()->findOrFail($conversation);

        $threadIds = $conversation->customer?->threads()->pluck('threads.id') ?? collect();

        $message = Message::query()
            ->with('thread', 'user')
            ->whereIn('thread_id', $threadIds)
            ->where('channel', Channel::Email)
            ->findOrFail($message);

        $data = $message->channel_data ?? [];
        $footer = $data['footer_html'] ?? null;

        $html = $data['original_html']
            ?? ($message->body_html === null ? null : $message->body_html.($footer ?? ''));

        $text = $data['body_plain']
            ?? ($footer === null ? $message->body : $message->body."\n\n".$sanitizer->toPlainText($footer));

        return response()->json([
            'original' => [
                'id' => $message->id,
                'direction' => $message->direction->value,
                'subject' => $message->thread->subject,
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
                'cc' => $data['cc'] ?? null,
                'sentAt' => $message->sent_at,
                'author' => $message->user?->name,
                'html' => $html,
                'text' => $text,
            ],
        ]);
    }

    /**
     * Which exchange the reply goes into.
     *
     * Three cases, in the order the composer offers them: a named existing
     * thread, a deliberately new one, or — when the writer said nothing —
     * whichever the customer last wrote on, which is where they are
     * expecting the answer.
     *
     * A named thread is resolved *through this conversation*, never by id
     * alone: an id belonging to another firm must not be answerable.
     */
    private function targetThread(StoreConversationMessageRequest $request, Conversation $conversation): ?Thread
    {
        $threadId = $request->validated('threadId');

        if ($threadId !== null) {
            $thread = $conversation->customer?->threads()->find($threadId);

            if ($thread === null) {
                abort(404);
            }

            return $thread;
        }

        if ($request->validated('newThread')) {
            return $this->startThread($request, $conversation);
        }

        return $conversation->replyThread();
    }

    /**
     * A new exchange with the same person, on the address the last one used.
     *
     * Only channels that thread can do this — on SMS a number *is* the
     * exchange, and a second thread on it would be an inbox entry the
     * customer's phone has no way of showing as separate.
     */
    private function startThread(StoreConversationMessageRequest $request, Conversation $conversation): Thread
    {
        $identityId = $request->validated('identityId');

        // Resolved through the conversation's own addresses, never the id
        // alone — starting an exchange on somebody else's mailbox would put
        // this firm's words in front of the wrong person.
        $identity = $identityId === null
            ? $conversation->replyThread()?->identity
            : $conversation->addresses()->firstWhere('id', $identityId);

        if ($identityId !== null && $identity === null) {
            abort(404);
        }

        $previous = $identity?->threads()->latest('id')->first();

        if ($identity === null) {
            throw ValidationException::withMessages([
                'body' => __('inbox.no_address_to_reply_to'),
            ]);
        }

        if (! $this->channels->for($identity->address_type->defaultChannel())->capabilities()->threadsByKey) {
            throw ValidationException::withMessages([
                'subject' => __('inbox.channel_has_one_thread'),
            ]);
        }

        return $identity->threads()->create([
            'corporation_id' => $conversation->corporation_id,
            'external_key' => (string) Str::uuid(),
            'subject' => $request->validated('subject'),
            'corporation_address_id' => $previous->corporation_address_id
                ?? $conversation->corporation->primaryAddress($identity->address_type)?->id,
        ]);
    }
}
