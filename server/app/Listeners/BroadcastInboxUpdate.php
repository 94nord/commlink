<?php

namespace App\Listeners;

use App\Events\DomainEventRecorded;
use App\Events\InboxUpdated;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Message;

/**
 * Turns the message- and note-related entries on the event spine into a push
 * to the inbox — sitting on top of the log rather than inside
 * IngestInboundMessage/SendOutboundMessage/ConversationNoteController
 * themselves, per EventRecorder's own contract.
 */
class BroadcastInboxUpdate
{
    private const TYPES = [
        'message.received', 'message.sent',
        // Arrives minutes after the send, long after the request that made
        // it returned — the line it writes only shows up if it is pushed.
        'message.delivery_failed',
        'note.created', 'note.updated', 'note.deleted',
        // Archiving moves a conversation between two lists, so everyone
        // else's queue is wrong until they hear about it.
        'conversation.archived', 'conversation.reopened',
    ];

    public function handle(DomainEventRecorded $event): void
    {
        if (! in_array($event->event->type, self::TYPES, true)) {
            return;
        }

        $subject = $event->event->subject;

        if ($subject instanceof Message) {
            // A message that came by no channel names its conversation
            // directly; every other one is reached through its address.
            $conversation = $subject->hasNoChannel()
                ? $subject->conversation
                : $subject->thread?->identity?->customer?->conversation;
        } elseif ($subject instanceof ConversationNote) {
            $conversation = $subject->conversation;
        } elseif ($subject instanceof Conversation) {
            $conversation = $subject;
        } else {
            return;
        }

        if ($conversation === null) {
            return;
        }

        InboxUpdated::dispatch($subject->corporation_id, $conversation->id);
    }
}
