import TagChip from '@/components/tags/tag-chip';
import type { TagRef } from '@/components/tags/types';
import { cn } from '@/lib/utils';

/** A table row's tags, on their own line under the row's name. Nothing when there are none. */
export default function RowTags({ tags, className }: { tags: TagRef[]; className?: string }) {
    if (tags.length === 0) return null;

    return (
        <div className={cn('mt-1 flex flex-wrap gap-1', className)}>
            {tags.map((tag) => (
                <TagChip key={tag.id} tag={tag} />
            ))}
        </div>
    );
}
