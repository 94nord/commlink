import { api } from '@/api/client';
import type { TagColor } from '@/components/tags/colors';
import { useQuery } from '@tanstack/react-query';

/** A tag as it sits on a record (server: HasTags::presentTags). */
export interface TagRef {
    id: number;
    name: string;
    color: TagColor;
    projectId: number | null;
    projectName: string | null;
}

export interface PoolTag {
    id: number;
    name: string;
    color: TagColor;
    usage: number;
}

export interface PoolProject {
    id: number;
    name: string;
    archivedAt: string | null;
    /** Live sager in the projekt. */
    caseFileCount: number;
    tags: PoolTag[];
}

/** The firm's whole tag pool (server: TagController::index). */
export interface TagPool {
    projects: PoolProject[];
    tags: PoolTag[];
}

/** What a tag can be put on, by the name the API uses. */
export type TaggableType = 'customer' | 'case_file';

export function useTagPool() {
    return useQuery({
        queryKey: ['tags'],
        queryFn: () => api.get<TagPool>('/api/tags'),
    });
}

/**
 * The tags that can be picked, flattened: standalone ones and those in a
 * projekt that is not archived (docs/cases-plan.md, decision 6).
 */
export function usableTags(pool: TagPool | undefined): TagRef[] {
    if (!pool) return [];
    return [
        ...pool.projects
            .filter((project) => project.archivedAt === null)
            .flatMap((project) =>
                project.tags.map((tag) => ({ id: tag.id, name: tag.name, color: tag.color, projectId: project.id, projectName: project.name })),
            ),
        ...pool.tags.map((tag) => ({ id: tag.id, name: tag.name, color: tag.color, projectId: null, projectName: null })),
    ];
}

/** "Boligforening X / Afd. 12" — the projekt says which "Afd. 12". */
export function tagLabel(tag: Pick<TagRef, 'name' | 'projectName'>): string {
    return tag.projectName ? `${tag.projectName} / ${tag.name}` : tag.name;
}
