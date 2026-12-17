<?php

namespace App\Models\Concerns;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Something tags can be put on: a customer, a sag (docs/cases-plan.md,
 * decision 7) or a conversation — the team's state about a person right
 * now, where a customer's tags are lasting facts about them.
 */
trait HasTags
{
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->orderBy('tags.name');
    }

    /**
     * Records carrying every one of the given tags.
     *
     * @param  list<int>  $tagIds
     */
    public function scopeWithAllTags(Builder $query, array $tagIds): Builder
    {
        foreach (array_unique($tagIds) as $tagId) {
            $query->whereHas('tags', fn ($tags) => $tags->whereKey($tagId));
        }

        return $query;
    }

    /**
     * The tags as the API shows them on a record.
     *
     * @return list<array<string, mixed>>
     */
    public function presentTags(): array
    {
        return $this->tags->map(fn (Tag $tag) => [
            'id' => $tag->id,
            'name' => $tag->name,
            'color' => $tag->color->value,
            'projectId' => $tag->project_id,
            'projectName' => $tag->project?->name,
        ])->values()->all();
    }
}
