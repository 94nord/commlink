<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreConversationNoteRequest;
use App\Http\Requests\UpdateConversationNoteRequest;
use App\Inbox\Support\HtmlSanitizer;
use App\Models\ConversationNote;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Staff-only annotations on a conversation. Never routed through a channel
 * adapter, never seen by the customer — see the migration on
 * conversation_notes for why this is its own model rather than a Message
 * variant.
 *
 * Everyone in the firm is an admin (D2, no roles yet), so — like writing to
 * any conversation — any staff member may edit or delete any note, not only
 * the one who wrote it.
 */
class ConversationNoteController extends Controller
{
    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    public function store(StoreConversationNoteRequest $request, int $conversation): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $conversation = $corporation->conversations()->findOrFail($conversation);

        $note = $conversation->notes()->create([
            'corporation_id' => $corporation->id,
            'user_id' => $request->user()->id,
            ...$this->body($request->validated('body'), $request->validated('bodyHtml')),
        ]);

        EventRecorder::record($corporation, 'note.created', subject: $note);

        return response()->json(['note' => $this->present($note)], 201);
    }

    public function update(UpdateConversationNoteRequest $request, int $conversation, int $note): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $conversation = $corporation->conversations()->findOrFail($conversation);
        $note = $conversation->notes()->findOrFail($note);

        $note->update($this->body($request->validated('body'), $request->validated('bodyHtml')));

        EventRecorder::record($corporation, 'note.updated', subject: $note);

        return response()->json(['note' => $this->present($note)]);
    }

    /**
     * `$bodyHtml` is what the TipTap editor produced, raw and untrusted — the
     * same rule as an outbound message: it is sanitized here, and the plain
     * `body` is derived from it rather than trusted from the caller, so the
     * two can never disagree.
     *
     * @return array{body: string, body_html: ?string}
     */
    private function body(string $body, ?string $bodyHtml): array
    {
        if ($bodyHtml === null) {
            return ['body' => $body, 'body_html' => null];
        }

        return [
            'body' => $this->sanitizer->toPlainText($bodyHtml),
            'body_html' => $this->sanitizer->sanitize($bodyHtml),
        ];
    }

    public function destroy(Request $request, int $conversation, int $note): Response
    {
        $corporation = $request->user()->corporation;
        $conversation = $corporation->conversations()->findOrFail($conversation);
        $note = $conversation->notes()->findOrFail($note);

        // Recorded before the delete: the broadcast listener resolves this
        // event's subject from the database by id when it fires, which
        // happens synchronously, inside record() — after the row is gone
        // there would be nothing left to resolve.
        EventRecorder::record($corporation, 'note.deleted', subject: $note);

        $note->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ConversationNote $note): array
    {
        return [
            'id' => $note->id,
            'body' => $note->body,
            'bodyHtml' => $note->body_html,
            'createdAt' => $note->created_at,
            'updatedAt' => $note->updated_at,
            'author' => $note->user ? [
                'id' => $note->user->id,
                'name' => $note->user->name,
            ] : null,
        ];
    }
}
