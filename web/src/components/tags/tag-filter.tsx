import TagList from '@/components/tags/tag-list';
import { useTagPool, type TagPool, type TagRef } from '@/components/tags/types';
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
        <TagList
            tags={selected}
            allowCreate={false}
            label={t('filter_by_tag')}
            onAdd={(tag) => set([...tagIds, tag.id])}
            onRemove={(tag) => set(tagIds.filter((id) => id !== tag.id))}
            triggerVariant="outline"
            triggerClassName={triggerClassName}
            className={className}
        />
    );
}
