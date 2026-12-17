<?php

namespace App\Inbox;

use App\Enums\ConversationStatus;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * What narrows the inbox list (docs/cases-plan.md, slice 6), in one place
 * so the list, a saved visning and its count in the sidebar all mean the
 * same thing by the same words.
 *
 * - `status`: `awaiting` (open, and the firm owes a reply), `open` or
 *   `archived`.
 * - `tags`: every one must match — on the conversation itself, on the
 *   person, or on a sag one of their messages is about.
 * - `channel`: they have written or been written to on it.
 * - `case`: `has` — some message is about a sag; `none` — none is.
 * - `q`: name, any address, a case number, or words in a message.
 *
 * Channel-blind like the rest of the core: a channel is matched by the
 * value stored on messages, never by knowing what it is.
 */
class ConversationFilters
{
    public const STATUSES = ['awaiting', 'open', 'archived'];

    /**
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'status' => ['nullable', Rule::in(self::STATUSES)],
            $prefix.'tags' => ['nullable', 'array', 'max:20'],
            $prefix.'tags.*' => ['integer'],
            $prefix.'channel' => ['nullable', 'string', 'max:32'],
            $prefix.'case' => ['nullable', Rule::in(['has', 'none'])],
            $prefix.'q' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * A filter set in its one stored shape, whatever was missing or blank.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: string, tags: list<int>, channel: string|null, case: string|null, q: string|null}
     */
    public static function normalize(array $input): array
    {
        $q = trim((string) ($input['q'] ?? ''));

        return [
            'status' => in_array($input['status'] ?? null, self::STATUSES, true) ? $input['status'] : 'awaiting',
            'tags' => array_values(array_unique(array_map('intval', (array) ($input['tags'] ?? [])))),
            'channel' => filled($input['channel'] ?? null) ? (string) $input['channel'] : null,
            'case' => in_array($input['case'] ?? null, ['has', 'none'], true) ? $input['case'] : null,
            'q' => $q === '' ? null : $q,
        ];
    }

    /**
     * @param  Builder<Conversation>  $query
     * @param  array{status: string, tags: list<int>, channel: string|null, case: string|null, q: string|null}  $filters
     * @return Builder<Conversation>
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        $query
            // A conversation exists only where something was said; one whose
            // history has all moved away is no longer an inbox item.
            ->whereNotNull('conversations.last_message_id')
            ->where('conversations.status', $filters['status'] === 'archived' ? ConversationStatus::Archived : ConversationStatus::Open)
            ->when($filters['status'] === 'awaiting', fn ($q) => $q->whereNotNull('conversations.awaiting_since'));

        foreach ($filters['tags'] as $tagId) {
            $query->where(fn ($q) => $q
                ->whereExists(fn (QueryBuilder $sub) => $sub->from('taggables')
                    ->where('taggables.tag_id', $tagId)
                    ->where('taggables.taggable_type', Conversation::class)
                    ->whereColumn('taggables.taggable_id', 'conversations.id'))
                ->orWhereExists(fn (QueryBuilder $sub) => $sub->from('taggables')
                    ->where('taggables.tag_id', $tagId)
                    ->where('taggables.taggable_type', Customer::class)
                    ->whereColumn('taggables.taggable_id', 'conversations.customer_id'))
                ->orWhereExists(fn (QueryBuilder $sub) => self::messages($sub)
                    ->join('taggables', fn ($join) => $join->on('taggables.taggable_id', '=', 'messages.case_file_id')
                        ->where('taggables.taggable_type', CaseFile::class))
                    ->where('taggables.tag_id', $tagId)));
        }

        if ($filters['channel'] !== null) {
            $query->whereExists(fn (QueryBuilder $sub) => self::messages($sub)->where('messages.channel', $filters['channel']));
        }

        if ($filters['case'] === 'has') {
            $query->whereExists(fn (QueryBuilder $sub) => self::messages($sub)->whereNotNull('messages.case_file_id'));
        } elseif ($filters['case'] === 'none') {
            $query->whereNotExists(fn (QueryBuilder $sub) => self::messages($sub)->whereNotNull('messages.case_file_id'));
        }

        if ($filters['q'] !== null) {
            $like = '%'.mb_strtolower(addcslashes($filters['q'], '%_\\')).'%';

            $query->where(fn ($q) => $q
                ->whereExists(fn (QueryBuilder $sub) => $sub->from('customers')
                    ->whereColumn('customers.id', 'conversations.customer_id')
                    ->whereRaw('lower(customers.name) like ? escape ?', [$like, '\\']))
                ->orWhereExists(fn (QueryBuilder $sub) => $sub->from('identities')
                    ->whereColumn('identities.customer_id', 'conversations.customer_id')
                    ->whereRaw('lower(identities.value) like ? escape ?', [$like, '\\']))
                ->orWhereExists(fn (QueryBuilder $sub) => $sub->from('case_files')
                    ->whereColumn('case_files.customer_id', 'conversations.customer_id')
                    ->whereRaw('lower(case_files.reference) like ? escape ?', [$like, '\\']))
                ->orWhereExists(fn (QueryBuilder $sub) => self::messages($sub)
                    ->whereRaw('lower(messages.body) like ? escape ?', [$like, '\\'])));
        }

        return $query;
    }

    /**
     * Every message this conversation's person has — through their
     * addresses, released ones included, since history follows the address.
     */
    private static function messages(QueryBuilder $sub): QueryBuilder
    {
        return $sub->from('messages')
            ->join('threads', 'threads.id', '=', 'messages.thread_id')
            ->join('identities', 'identities.id', '=', 'threads.identity_id')
            ->whereColumn('identities.customer_id', 'conversations.customer_id')
            ->select(DB::raw(1));
    }
}
