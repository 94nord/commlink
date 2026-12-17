<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\MessageDirection;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A single message that was actually sent or received. Append-only: no
 * updates, no soft deletes, no moving between threads. Everything the inbox
 * does above this row — linking a number to a customer, merging two of them,
 * unlinking a wrong guess — is arranged so this record never has to change.
 *
 * channel_data carries whatever the receiving or sending channel needs to
 * remember (for SMS: the from/to pair and the provider's message id). The
 * core reads none of it; only that channel's adapter does.
 *
 * Exactly one of `thread_id` and `conversation_id` is ever set. Nearly every
 * message travelled on an address and hangs off its thread; one that arrived
 * by no channel at all — photos handed in through an upload link — hangs off
 * the conversation instead and has a null `channel` to say so. See the
 * migration that made both nullable for why this is not a separate table.
 */
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /**
     * So a message made in memory says what the column defaults to.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'automatic' => false,
    ];

    protected $fillable = [
        'corporation_id',
        'thread_id',
        'conversation_id',
        'case_file_id',
        'user_id',
        'channel',
        'direction',
        'body',
        'body_html',
        'channel_data',
        'sent_at',
        'automatic',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'direction' => MessageDirection::class,
            'channel_data' => 'array',
            'sent_at' => 'datetime',
            'automatic' => 'boolean',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    /**
     * The sag this message is about, if any (docs/cases-plan.md, slice 3).
     */
    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * Set only on a message that came by no channel, in place of a thread —
     * everything else reaches its conversation through the thread's address.
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Did this arrive by no channel at all?
     *
     * True for an upload-link handover: there is no address behind it, so it
     * has no thread, shows only in the merged view, and can never be replied
     * to on the thing it came in on.
     */
    public function hasNoChannel(): bool
    {
        return $this->thread_id === null;
    }

    /**
     * The staff member who wrote an outbound message. Inbound messages come
     * from the customer and have none.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Files that arrived with this message — pictures from an MMS today.
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(MessageAttachment::class);
    }

    public function isInbound(): bool
    {
        return $this->direction === MessageDirection::Inbound;
    }

    /**
     * The invitation recipient this message was sent to, when it is an
     * invitation (docs/invitations-plan.md) — what the timeline's chip
     * links to.
     */
    public function invitationRecipient(): HasOne
    {
        return $this->hasOne(InvitationRecipient::class);
    }

    /**
     * The udsendelse row this message delivered, if any — shown as a chip.
     */
    public function broadcastRecipient(): HasOne
    {
        return $this->hasOne(BroadcastRecipient::class);
    }
}
