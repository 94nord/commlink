<?php

namespace App\Tags;

use App\Enums\TagColor;
use App\Models\Tag;

/**
 * Which colour each of a firm's tags gets. The rule:
 *
 * 1. A name has a preferred colour (TagColor::forName).
 * 2. Tags are taken oldest first; one whose preferred colour an older tag
 *    already has moves on round the palette to the next free one.
 * 3. Once every colour is taken, it keeps its preferred colour.
 *
 * So tags differ in colour as long as there are colours to go round, and a
 * new tag never changes an older one's. Worked out once per firm per
 * request (bound scoped), from just the ids and names.
 */
class TagPalette
{
    /** @var array<int, array<int, array{name: string, color: TagColor}>> */
    private array $byCorporation = [];

    public function colorFor(Tag $tag): TagColor
    {
        $entry = $this->byCorporation[$tag->corporation_id][$tag->id] ?? null;

        // A tag made or renamed since the map was drawn: draw it again.
        if ($entry === null || $entry['name'] !== $tag->name) {
            $this->byCorporation[$tag->corporation_id] = $this->draw($tag->corporation_id);
            $entry = $this->byCorporation[$tag->corporation_id][$tag->id] ?? null;
        }

        return $entry['color'] ?? TagColor::forName((string) $tag->name);
    }

    /**
     * @return array<int, array{name: string, color: TagColor}>
     */
    private function draw(int $corporationId): array
    {
        $palette = TagColor::cases();
        $size = count($palette);
        $taken = [];
        $map = [];

        $tags = Tag::query()->where('corporation_id', $corporationId)->orderBy('id')->get(['id', 'name']);

        foreach ($tags as $tag) {
            $preferred = array_search(TagColor::forName($tag->name), $palette, true);
            $index = $preferred;

            if (count($taken) < $size) {
                while (isset($taken[$index])) {
                    $index = ($index + 1) % $size;
                }
            }

            $taken[$index] = true;
            $map[$tag->id] = ['name' => $tag->name, 'color' => $palette[$index]];
        }

        return $map;
    }
}
