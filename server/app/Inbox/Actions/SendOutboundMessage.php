<?php

namespace App\Inbox\Actions;

use App\Enums\MessageDirection;
use App\Inbox\ChannelRegistry;
use App\Inbox\Support\HtmlSanitizer;
use App\Models\CaseFile;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Support\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sends a message on a thread and records that it happened.
 *
 * Sending is synchronous. A queued send would need a worker watching it, and
 * a text that silently failed in a jobs table nobody reads is worse than one
 * that fails in front of the person who wrote it. The whole thing is wrapped
 * in a transaction so a refused send leaves no trace: the timeline must
 * never show a message to the customer that the customer never got.
 *
 * Channel-agnostic: which channel this goes out on is whatever the thread's
 * address speaks, and the adapter behind it does the rest.
 */
class SendOutboundMessage
{
    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    /**
     * `$bodyHtml` is what the composer produced, raw and untrusted. It is
     * sanitized here rather than at the edge because this is the one place
     * every send passes through, and because the plain-text `body` is
     * *derived* from it rather than taken from the caller: two versions of
     * the same message that disagree is worse than either one alone, and
     * the client has no business deciding what the searchable text says.
     */
    public function handle(Thread $thread, string $body, ?User $author = null, ?string $bodyHtml = null, bool $withFooter = false, ?CaseFile $caseFile = null): Message
    {
        // The words survive either way, because the plain form is derived
        // from the rich one rather than being a separate thing to keep in
        // step.
        if ($bodyHtml !== null) {
            $body = $this->sanitizer->toPlainText($bodyHtml);
            $bodyHtml = $this->sanitizer->sanitize($bodyHtml);
        }

        // The firm's own footer, added here rather than by the client: the
        // client only says whether this message carries it. Only under a
        // formatted message — a channel without formatting gets none.
        $footer = $withFooter && $bodyHtml !== null ? $thread->corporation->email_footer_html : null;
        $footer = $footer === null || trim($footer) === '' ? null : $this->sanitizer->sanitize($footer);

        return $this->deliver($thread, $body, $bodyHtml, $author, footerHtml: $footer, caseFile: $caseFile);
    }

    /**
     * Sends content the system composed itself — an invitation, later a
     * confirmation — whose HTML is already safe and whose plain form says
     * something the HTML cannot be stripped down to (a link's address, not
     * only its label). Nothing a person typed may come in this way.
     *
     * `$quiet` is for messages that belong in the timeline but must not
     * reorder the inbox (decision 6 of docs/invitations-plan.md): sent to 80
     * people at once, they would bury every conversation somebody is
     * actually answering, and take them out of Afventer.
     *
     * `$caseFile` is the sag the message is about (docs/cases-plan.md,
     * decision 12); the caller has checked it is the recipient's own.
     */
    public function deliver(Thread $thread, string $body, ?string $bodyHtml = null, ?User $author = null, bool $quiet = false, ?string $footerHtml = null, ?CaseFile $caseFile = null): Message
    {
        $addressType = $thread->identity->address_type;

        // Every send funnels through here, so this is where being switched
        // off actually bites — a bypassed UI, an old browser tab or a direct
        // API call all hit the same refusal.
        $module = $addressType->module();

        if (! $thread->corporation->hasModule($module)) {
            throw ValidationException::withMessages([
                'body' => __('inbox.module_not_enabled', ['module' => $module->value]),
            ]);
        }

        // The address decides what can reach it; a plain message goes out on
        // that address type's ordinary channel.
        $channel = $addressType->defaultChannel();
        $adapter = $this->channels->for($channel);

        $capabilities = $adapter->capabilities();

        // A channel that carries no formatting gets none: the markup would
        // otherwise arrive as literal tags in front of the customer.
        if (! $capabilities->supportsRichText) {
            $bodyHtml = null;
            $footerHtml = null;
        }

        if (trim($body) === '') {
            throw ValidationException::withMessages([
                'body' => __('inbox.nothing_to_send'),
            ]);
        }

        // How much fits in one message is the channel's business, so it is
        // checked here against what the adapter declares rather than being
        // guessed at by a form request that cannot know the channel.
        $limit = $capabilities->maxBodyLength;

        if ($limit !== null && mb_strlen($body) > $limit) {
            throw ValidationException::withMessages([
                'body' => __('inbox.message_too_long', ['channel' => $channel->value, 'limit' => $limit]),
            ]);
        }

        return DB::transaction(function () use ($thread, $body, $bodyHtml, $author, $channel, $adapter, $quiet, $footerHtml, $caseFile) {
            $message = $thread->messages()->create([
                'corporation_id' => $thread->corporation_id,
                'user_id' => $author?->id,
                // Named for this message, else the sag the thread is linked to.
                'case_file_id' => $caseFile?->id ?? $thread->case_file_id,
                'channel' => $channel,
                'direction' => MessageDirection::Outbound,
                'body' => $body,
                'body_html' => $bodyHtml,
                'sent_at' => now(),
                'channel_data' => $footerHtml === null ? null : ['footer_html' => $footerHtml],
            ]);

            $channelData = $adapter->send($message);

            if ($channelData !== []) {
                $message->update(['channel_data' => [...($message->channel_data ?? []), ...$channelData]]);
            }

            $conversation = $thread->identity->customer->conversation;

            if ($quiet) {
                $conversation?->showQuietly($message);
            } else {
                $conversation?->touchLastMessage($message);
            }

            EventRecorder::record(
                $thread->corporation,
                'message.sent',
                subject: $message,
                actor: $author,
            );

            return $message;
        });
    }
}
