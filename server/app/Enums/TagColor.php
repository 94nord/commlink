<?php

namespace App\Enums;

use App\Models\Corporation;

/**
 * The palette a tag's colour comes from — names, not hex, so the web app
 * decides how each looks in light and dark. Every tag has one, so tags can
 * be told apart at a glance in a list or a filter.
 */
enum TagColor: string
{
    case Red = 'red';
    case Orange = 'orange';
    case Amber = 'amber';
    case Lime = 'lime';
    case Green = 'green';
    case Teal = 'teal';
    case Cyan = 'cyan';
    case Blue = 'blue';
    case Indigo = 'indigo';
    case Violet = 'violet';
    case Pink = 'pink';
    case Slate = 'slate';

    /**
     * The colour fewest of the firm's tags have, in palette order on a tie,
     * so new tags spread over the palette before any colour repeats.
     */
    public static function nextFor(Corporation $corporation): self
    {
        $used = $corporation->tags()->toBase()
            ->selectRaw('color, count(*) as uses')
            ->groupBy('color')
            ->pluck('uses', 'color');

        return collect(self::cases())
            ->sortBy(fn (self $color, int $index) => [(int) ($used[$color->value] ?? 0), $index])
            ->first();
    }
}
