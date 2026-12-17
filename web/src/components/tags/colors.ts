/**
 * The tag palette (server: App\Enums\TagColor). The server works out each
 * tag's colour from its name; how each looks, in light and dark, is decided
 * here. Nine clearly different colours, never two shades of one. Written
 * out in full so Tailwind sees every class.
 */
export const TAG_COLORS = ['red', 'orange', 'yellow', 'green', 'cyan', 'blue', 'purple', 'pink', 'gray'] as const;

export type TagColor = (typeof TAG_COLORS)[number];

const CHIP: Record<TagColor, string> = {
    red: 'border-red-300 bg-red-100 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-200',
    orange: 'border-orange-300 bg-orange-100 text-orange-900 dark:border-orange-800 dark:bg-orange-950 dark:text-orange-200',
    yellow: 'border-yellow-300 bg-yellow-100 text-yellow-900 dark:border-yellow-800 dark:bg-yellow-950 dark:text-yellow-200',
    green: 'border-green-300 bg-green-100 text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-200',
    cyan: 'border-cyan-300 bg-cyan-100 text-cyan-900 dark:border-cyan-800 dark:bg-cyan-950 dark:text-cyan-200',
    blue: 'border-blue-300 bg-blue-100 text-blue-900 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-200',
    purple: 'border-purple-300 bg-purple-100 text-purple-900 dark:border-purple-800 dark:bg-purple-950 dark:text-purple-200',
    pink: 'border-pink-300 bg-pink-100 text-pink-900 dark:border-pink-800 dark:bg-pink-950 dark:text-pink-200',
    gray: 'border-neutral-300 bg-neutral-100 text-neutral-800 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200',
};

const DOT: Record<TagColor, string> = {
    red: 'bg-red-500',
    orange: 'bg-orange-500',
    yellow: 'bg-yellow-400',
    green: 'bg-green-500',
    cyan: 'bg-cyan-500',
    blue: 'bg-blue-600',
    purple: 'bg-purple-500',
    pink: 'bg-pink-500',
    gray: 'bg-neutral-500',
};

function known(color: string | undefined): TagColor {
    return TAG_COLORS.includes(color as TagColor) ? (color as TagColor) : 'gray';
}

/** Border, fill and text for a tag chip. */
export function tagChipClass(color: string | undefined): string {
    return CHIP[known(color)];
}

/** A solid swatch: the dot beside a tag in a picker or a list. */
export function tagDotClass(color: string | undefined): string {
    return DOT[known(color)];
}
