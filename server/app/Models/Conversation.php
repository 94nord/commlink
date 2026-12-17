<?php

namespace App\Models;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Models\Concerns\HasTags;
use Carbon\CarbonInterface;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * The team's state about one person: status now, ownership and watchers
 * later. It owns neither messages nor addresses — those belong to the
 * customer — which is why it can be created late and still be complete.
 *
 * It exists only once something has been said. A customer whose number is
 * merely written down has no conversation and is not an inbox item; the
 * first message in either direction brings one into being.
 *
 * The person may have no name yet. That is a first-class state, not a
 * defect: the firm reads and replies the whole time, and the conversation
 * shows the number until somebody says who it is.
 */
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory, HasTags, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'customer_id',
        'owner_id',
        'status',
        'last_message_at',
        'last_message_id',
        'awaiting_since',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_message_at' => 'datetime',
            'awaiting_since' => 'datetime',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    /**
     * The person this conversation belongs to, once somebody has said who
     * that is. Null means anonymous.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Reserved for the later "take over" feature — never written yet.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * The addresses this exchange happens over — the customer's, since an
     * address is a fact about a person rather than about a conversation.
     *
     * @return Collection<int, Identity>
     */
    public function addresses(): Collection
    {
        return $this->customer?->identities ?? collect();
    }

    /**
     * The unified timeline: everything said to or by this person, oldest
     * first, across every address and channel.
     *
     * @return Builder<Message>
     */
    public function timeline(): Builder
    {
        if ($this->customer === null) {
            return Message::query()->whereRaw('1 = 0');
        }

        return $this->customer->timeline();
    }

    /**
     * The newest message, denormalized so the inbox list can show a preview
     * per row without walking every thread. Always written together with
     * last_message_at.
     */
    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'last_message_id');
    }

    /**
     * Record that this message is now the newest one here.
     *
     * Also moves the awaiting clock, since this is the one place every write
     * path already passes through — inbound, outbound and photo upload alike
     * — and the message itself carries everything the rule needs.
     */
    public function touchLastMessage(Message $message): void
    {
        $this->update([
            'last_message_at' => $message->sent_at,
            'last_message_id' => $message->getKey(),
            'awaiting_since' => $this->awaitingSinceAfter($message),
        ]);
    }

    /**
     * A message that is in the timeline without reordering the inbox.
     *
     * The position and the awaiting clock stay as they were. Only a
     * conversation with nothing in it yet takes the message as its last, so
     * it can be listed at all — with no time to sort by, it goes below every
     * conversation that has had real activity, and the first reply moves it
     * up like any other.
     */
    public function showQuietly(Message $message): void
    {
        if ($this->last_message_id === null) {
            $this->update(['last_message_id' => $message->getKey()]);
        }
    }

    /**
     * Where the awaiting clock stands once this message has landed.
     *
     * Kept incrementally rather than derived on read, and deliberately
     * equivalent to what deriveAwaitingSince() would work out from the whole
     * timeline — the two must never disagree.
     */
    private function awaitingSinceAfter(Message $message): ?CarbonInterface
    {
        if ($message->direction === MessageDirection::Inbound) {
            // Somebody already waiting keeps their place: the clock runs from
            // the first thing nobody answered, not the last thing said.
            return $this->awaiting_since ?? $message->sent_at;
        }

        // An outbound nobody wrote is not an answer. Automated sends have no
        // author, and letting one stop the clock would mean a fresh lead went
        // quiet the moment the firm's own acknowledgement went out.
        if ($message->user_id === null) {
            return $this->awaiting_since;
        }

        return null;
    }

    /**
     * Work out the newest message again from scratch. Needed after a merge
     * or an unlink, when the set of threads gathered here has changed and
     * the previous answer may have walked off to another conversation.
     */
    public function recomputeLastMessage(): void
    {
        $latest = $this->timeline()
            ->reorder()
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        $this->update([
            'last_message_at' => $latest?->sent_at,
            'last_message_id' => $latest?->getKey(),
            'awaiting_since' => $this->deriveAwaitingSince(),
        ]);
    }

    /**
     * The awaiting clock read off the timeline alone: the oldest message from
     * the customer that nobody has answered since.
     *
     * The expensive half of the pair above, used where the set of messages
     * gathered here has changed underneath the incremental answer.
     */
    private function deriveAwaitingSince(): ?CarbonInterface
    {
        $lastAnswer = $this->timeline()
            ->reorder()
            ->where('direction', MessageDirection::Outbound)
            ->whereNotNull('user_id')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        return $this->timeline()
            ->reorder()
            ->where('direction', MessageDirection::Inbound)
            // An out-of-office is not somebody waiting for an answer.
            ->where('automatic', false)
            // Ordering here is by (sent_at, id) — a merge can bring older
            // messages in under newer ids — so "after the last answer" is
            // that same pair compared as one.
            ->when($lastAnswer !== null, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query
                    ->where('sent_at', '>', $lastAnswer->sent_at)
                    ->orWhere(fn (Builder $query) => $query
                        ->where('sent_at', $lastAnswer->sent_at)
                        ->where('messages.id', '>', $lastAnswer->getKey())),
            ))
            ->orderBy('sent_at')
            ->orderBy('id')
            ->first()?->sent_at;
    }

    /**
     * Bring an archived conversation back into the queue, saying whether that
     * changed anything — the caller records the event only if it did, so a
     * customer writing twice to a live conversation does not log a reopen
     * each time.
     */
    public function reopen(): bool
    {
        if ($this->status === ConversationStatus::Open) {
            return false;
        }

        $this->update(['status' => ConversationStatus::Open]);

        return true;
    }

    /**
     * Where a reply written now should go out.
     *
     * The customer's last inbound message decides it: answering them on the
     * thread they last wrote on is what makes the reply land in the right
     * place on their phone or in their mail client. With nothing inbound yet
     * — a conversation the firm started — the most recent thread is the only
     * candidate there is.
     */
    public function replyThread(): ?Thread
    {
        $threadIds = $this->customer?->threads()->pluck('threads.id') ?? collect();

        if ($threadIds->isEmpty()) {
            return null;
        }

        $latestInbound = Message::query()
            ->whereIn('thread_id', $threadIds)
            ->where('direction', MessageDirection::Inbound)
            // An out-of-office on some old exchange must not pull the reply
            // over there.
            ->where('automatic', false)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        if ($latestInbound !== null) {
            return $latestInbound->thread;
        }

        return Thread::query()->whereIn('id', $threadIds)->orderByDesc('id')->first();
    }

    /**
     * The photo upload links handed out for this exchange. Only the newest
     * live one is ever current; generating another closes the rest.
     */
    public function uploadLinks(): HasMany
    {
        return $this->hasMany(UploadLink::class);
    }

    /**
     * Staff-only annotations on this conversation — never sent to the
     * customer, and unlike the timeline, editable and deletable.
     */
    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }

    /**
     * The messages that hang off this conversation directly — the ones that
     * arrived by no channel, so there is no address and no thread to reach
     * them through. Everything that *did* travel is found via `timeline()`
     * instead, which gathers both.
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Note that everything said here has now been seen by this person.
     *
     * The marker is the newest message, so anything that arrives afterwards
     * counts as unread again.
     */
    public function markReadBy(User $user): void
    {
        ConversationRead::updateOrCreate(
            ['conversation_id' => $this->getKey(), 'user_id' => $user->getKey()],
            ['corporation_id' => $this->corporation_id, 'last_read_message_id' => $this->last_message_id],
        );
    }

    /**
     * How many messages *from the customer* this person has not seen.
     * Automatic replies are not counted: nobody has to catch up on an
     * out-of-office.
     *
     * Only inbound: a colleague's reply is not something you have to catch
     * up on, and counting it would leave the whole firm looking behind
     * whenever anybody answered anything.
     */
    public function unreadCountFor(User $user): int
    {
        $marker = ConversationRead::query()
            ->where('conversation_id', $this->getKey())
            ->where('user_id', $user->getKey())
            ->value('last_read_message_id');

        return $this->timeline()
            ->reorder()
            ->where('direction', MessageDirection::Inbound)
            ->where('automatic', false)
            ->when($marker !== null, fn ($query) => $query->where('messages.id', '>', $marker))
            ->count();
    }

    /**
     * Nobody has said who this is yet.
     */
    public function isAnonymous(): bool
    {
        return ! ($this->customer?->isNamed() ?? false);
    }

    /**
     * What the inbox calls this conversation — the person's name once known,
     * otherwise the address they were first reached at.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->customer?->display_name,
        );
    }
}
