<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConversationThreadController extends Controller
{
    /**
     * Link a thread to one of the person's sager, change it, or take it off.
     *
     * The thread's messages follow: those about no sag, or about the sag the
     * thread was linked to before, move to the new one (or to none). A
     * message sent about another sag on purpose keeps it. New messages in
     * the thread inherit the link (`SendOutboundMessage`,
     * `IngestInboundMessage`).
     */
    public function update(Request $request, int $conversation, int $thread): JsonResponse
    {
        $validated = $request->validate(['caseFileId' => ['present', 'nullable', 'integer']]);
        $conversation = $request->user()->corporation->conversations()->findOrFail($conversation);
        $customer = $conversation->customer;
        abort_if($customer === null, 404);
        $thread = $customer->threads()->findOrFail($thread);

        $caseFile = null;
        if ($validated['caseFileId'] !== null) {
            $caseFile = $customer->caseFiles()->find($validated['caseFileId']);
            if ($caseFile === null) {
                throw ValidationException::withMessages(['caseFileId' => __('The case does not belong to this customer.')]);
            }
        }

        $previous = $thread->case_file_id;

        if ($previous !== $caseFile?->id) {
            DB::transaction(function () use ($thread, $caseFile, $previous, $conversation) {
                $thread->update(['case_file_id' => $caseFile?->id]);

                Message::query()
                    ->where('thread_id', $thread->id)
                    ->where(fn ($query) => $query->whereNull('case_file_id')->when($previous !== null, fn ($q) => $q->orWhere('case_file_id', $previous)))
                    ->update(['case_file_id' => $caseFile?->id]);

                EventRecorder::record($conversation->corporation, 'thread.case_linked', subject: $thread, payload: [
                    'case_file_id' => $caseFile?->id,
                    'previous_case_file_id' => $previous,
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
}
