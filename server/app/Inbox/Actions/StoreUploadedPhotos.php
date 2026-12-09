<?php

namespace App\Inbox\Actions;

use App\Enums\MessageDirection;
use App\Models\Message;
use App\Models\UploadLink;
use App\Support\EventRecorder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Photos (and, since the link also takes PDFs, the odd invoice or
 * certificate) handed in through a texted link, filed as if the customer
 * had sent them — because they did. The link is only the door they came
 * through.
 *
 * And a door is not a transport: this hangs off the conversation with no
 * thread and no channel, the way a note does. Nothing carried it, so there
 * is no address to claim it arrived on, nothing to reply to it on, and it
 * shows in the merged view only — narrowing to a number or a mailbox is
 * asking what was said *there*, and this was not said there.
 *
 * It stays a Message all the same, unlike a note: the customer sent it, so
 * it belongs in the queue preview and in the unread count.
 *
 * One message per batch rather than one per file: somebody photographing a
 * leak from three angles said one thing, and three bubbles in the timeline
 * would misrepresent that.
 */
class StoreUploadedPhotos
{
    public function __construct(private readonly OpenConversation $open) {}

    /**
     * @param  list<UploadedFile>  $photos
     */
    public function handle(UploadLink $link, array $photos): Message
    {
        $corporation = $link->corporation;

        // Resolved before anything is written, and never trusted from the
        // link: a merge since the link was texted may have folded that
        // conversation into another one, and the photos belong wherever the
        // person is now — not on a record nobody opens any more.
        $live = $this->open->handle($link->conversation->customer);

        $message = DB::transaction(function () use ($corporation, $live, $photos) {
            return $live->messages()->create([
                'corporation_id' => $corporation->id,
                // No thread and no channel, on purpose: nothing carried
                // this. `channel_data` still records the door it came
                // through, which is the only thing there is to say about
                // how it arrived.
                'channel' => null,
                'direction' => MessageDirection::Inbound,
                'body' => '',
                'channel_data' => ['source' => 'upload_link', 'photo_count' => count($photos)],
                'sent_at' => now(),
            ]);
        });

        $this->storePhotos($message, $photos);

        // Handing in photos is the customer making contact, so it brings an
        // archived conversation back the same way a text does.
        if ($live->reopen()) {
            EventRecorder::record($corporation, 'conversation.reopened', subject: $live);
        }

        $live->touchLastMessage($message);

        $link->increment('upload_count', count($photos));

        EventRecorder::record($corporation, 'message.received', subject: $message);
        EventRecorder::record($corporation, 'upload_link.used', subject: $link, payload: [
            'message_id' => $message->id,
            'photo_count' => count($photos),
        ]);

        return $message;
    }

    /**
     * @param  list<UploadedFile>  $photos
     */
    private function storePhotos(Message $message, array $photos): void
    {
        foreach ($photos as $index => $photo) {
            $path = "attachments/{$message->corporation_id}/{$message->id}/{$index}";

            // Unlike an inbound MMS, nothing here is best-effort: the
            // customer is standing at the page waiting to be told it worked,
            // so a write that failed has to be an error they can see rather
            // than a picture that quietly never arrived.
            if (Storage::put($path, $photo->get()) === false) {
                throw new RuntimeException("could not write {$path}");
            }

            $message->attachments()->create([
                'corporation_id' => $message->corporation_id,
                'content_type' => $photo->getMimeType(),
                'filename' => $photo->getClientOriginalName(),
                'path' => $path,
                'byte_size' => $photo->getSize(),
            ]);
        }
    }
}
