<?php

namespace App\Enums;

/**
 * The palette a tag's colour comes from — names, not hex, so the web app
 * decides how each looks in light and dark.
 *
 * A tag's colour is not stored or chosen: it follows from its name by one
 * rule (`forName`), so the same name is always the same colour, on every
 * screen and for every firm, and different names spread over the palette.
 * Nine clearly different colours, never two shades of one, so a colour is
 * something to tell tags apart by.
 */
enum TagColor: string
{
    case Red = 'red';
    case Orange = 'orange';
    case Yellow = 'yellow';
    case Green = 'green';
    case Cyan = 'cyan';
    case Blue = 'blue';
    case Purple = 'purple';
    case Pink = 'pink';
    case Gray = 'gray';

    /**
     * The rule: FNV-1a over the name, trimmed and lower-cased, modulo the
     * palette. "Akut", "akut " and "AKUT" are one colour.
     */
    public static function forName(string $name): self
    {
        $hash = 0x811C9DC5;

        foreach (str_split(mb_strtolower(trim($name))) as $byte) {
            $hash ^= ord($byte);
            $hash = ($hash * 0x01000193) & 0xFFFFFFFF;
        }

        $cases = self::cases();

        return $cases[$hash % count($cases)];
    }
}
