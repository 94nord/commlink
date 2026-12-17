import TagChip from '@/components/tags/tag-chip';
import TagPicker from '@/components/tags/tag-picker';
import type { TagRef } from '@/components/tags/types';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

/**
 * The one way tags are shown and changed, wherever that is: a customer, a
 * sag. (A list's tag filter splits the same parts: its button in the
 * toolbar, its chips on a line under it — see tag-filter.tsx.) The button
 * comes first, so adding a tag never moves it; the chips gather after it
 * and wrap, each with a cross to take it off.
 *
 * It only reports what was picked or removed — where that goes (a record,
 * the URL, a message about to be sent) is the caller's business.
 */
export default function TagList({
    tags,
    onAdd,
    onRemove,
    label,
    allowCreate = true,
    triggerVariant = 'ghost',
    triggerClassName,
    className,
}: {
    tags: TagRef[];
    onAdd: (tag: TagRef) => void;
    onRemove: (tag: TagRef) => void;
    label?: ReactNode;
    /** Offer "Opret 'X'" when nothing matches. Off for filters. */
    allowCreate?: boolean;
    triggerVariant?: 'outline' | 'ghost';
    triggerClassName?: string;
    className?: string;
}) {
    return (
        <div className={cn('flex min-w-0 flex-wrap items-center gap-1.5', className)}>
            <TagPicker
                allowCreate={allowCreate}
                exclude={tags.map((tag) => tag.id)}
                label={label}
                onPick={onAdd}
                triggerVariant={triggerVariant}
                triggerClassName={triggerClassName}
            />
            {tags.map((tag) => (
                <TagChip key={tag.id} tag={tag} onRemove={() => onRemove(tag)} />
            ))}
        </div>
    );
}
