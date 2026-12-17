import TagChip from '@/components/tags/tag-chip';
import TagPicker from '@/components/tags/tag-picker';
import { useTagPool, type TagPool, type TagRef } from '@/components/tags/types';
import { cn } from '@/lib/utils';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router-dom';

/** Every tag in the pool, archived projekter included — a link may name one. */
function allTags(pool: TagPool | undefined): TagRef[] {
    if (!pool) return [];
    return [
        ...pool.projects.flatMap((project) =>
            project.tags.map((tag) => ({ id: tag.id, name: tag.name, color: tag.color, projectId: project.id, projectName: project.name })),
        ),
        ...pool.tags.map((tag) => ({ id: tag.id, name: tag.name, color: tag.color, projectId: null, projectName: null })),
    ];
}

/**
 * The tag filter on a list, kept in the URL as `?tag=1&tag=2`. Several
 * tags narrow: a row must carry all of them.
 */
export function useTagFilter(): { tagIds: number[]; query: string } {
    const [searchParams] = useSearchParams();
    const tagIds = searchParams.getAll('tag').map(Number).filter(Number.isInteger);
    return { tagIds, query: tagIds.map((id) => `&tag[]=${id}`).join('') };
}

/** `triggerClassName` sizes the picker's button to sit among a toolbar's own. */
export default function TagFilter({ triggerClassName, className }: { triggerClassName?: string; className?: string }) {
    const { t } = useTranslation('tags');
    const [searchParams, setSearchParams] = useSearchParams();
    const { data: pool } = useTagPool();
    const { tagIds } = useTagFilter();
    const known = allTags(pool);
    const selected = tagIds.map((id) => known.find((tag) => tag.id === id)).filter((tag): tag is TagRef => tag !== undefined);

    function set(next: number[]) {
        const query = new URLSearchParams(searchParams);
        query.delete('tag');
        // A narrower list starts on its first page.
        query.delete('page');
        next.forEach((id) => query.append('tag', String(id)));
        setSearchParams(query, { replace: true });
    }

    return (
        // The button first, so picking a tag never moves it: the chips
        // gather after it and wrap.
        <div className={cn('flex flex-wrap items-center gap-1.5', className)}>
            <TagPicker
                allowCreate={false}
                exclude={tagIds}
                label={t('filter_by_tag')}
                onPick={(tag) => set([...tagIds, tag.id])}
                triggerVariant="outline"
                triggerClassName={triggerClassName}
            />
            {selected.map((tag) => (
                <TagChip key={tag.id} tag={tag} onRemove={() => set(tagIds.filter((id) => id !== tag.id))} />
            ))}
        </div>
    );
}
