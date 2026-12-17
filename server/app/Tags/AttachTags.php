<?php

namespace App\Tags;

use App\Models\Corporation;
use App\Models\Tag;
use App\Models\User;
use App\Support\EventRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts the firm's tags on one record — a customer, a sag or a conversation
 * — leaving any it already carries, with `tag.attached` on the spine for
 * each one added.
 */
class AttachTags
{
    /**
     * The tags, checked: the firm's own, and none from an archived projekt.
     *
     * @param  list<int>  $tagIds
     * @return Collection<int, Tag>
     *
     * @throws ValidationException on `$errorKey`
     */
    public function resolve(Corporation $corporation, array $tagIds, string $errorKey = 'tagIds'): Collection
    {
        $tagIds = array_values(array_unique(array_map('intval', $tagIds)));
        $tags = $corporation->tags()->with('project')->whereKey($tagIds)->get();

        if ($tags->count() !== count($tagIds)) {
            throw ValidationException::withMessages([$errorKey => __('Some of the tags were not found.')]);
        }

        if ($tags->contains(fn (Tag $tag) => $tag->project?->isArchived())) {
            throw ValidationException::withMessages([$errorKey => __('The tag belongs to an archived project.')]);
        }

        return $tags;
    }

    /**
     * @param  Collection<int, Tag>  $tags
     * @return int how many were added
     */
    public function handle(Model $record, Collection $tags, ?User $user): int
    {
        if ($tags->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($record, $tags, $user) {
            $already = $record->tags()->pluck('tags.id');
            $added = 0;

            foreach ($tags->reject(fn (Tag $tag) => $already->contains($tag->id)) as $tag) {
                $record->tags()->attach($tag->id, ['created_by' => $user?->id, 'created_at' => now()]);
                EventRecorder::record($tag->corporation, 'tag.attached', subject: $record, actor: $user, payload: ['tag_id' => $tag->id, 'tag' => $tag->name]);
                $added++;
            }

            return $added;
        });
    }
}
