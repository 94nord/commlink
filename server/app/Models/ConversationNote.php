<?php

namespace App\Models;

use Database\Factories\ConversationNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff-only annotation on a conversation. See the migration for why this
 * is a separate table rather than a Message variant: it has no address, no
 * transport, and is never sent to the customer.
 */
class ConversationNote extends Model
{
    /** @use HasFactory<ConversationNoteFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'conversation_id',
        'user_id',
        'body',
        'body_html',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * The staff member who wrote it. Null if their account was later
     * deleted — the note's text outlives the author, same as a message's.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
