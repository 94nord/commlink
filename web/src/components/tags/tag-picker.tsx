import { api, ApiError } from '@/api/client';
import { tagDotClass } from '@/components/tags/colors';
import { tagLabel, usableTags, useTagPool, type TagRef } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

interface TagPickerProps {
    onPick: (tag: TagRef) => void;
    /** Tags already applied, left out of the list. */
    exclude?: number[];
    /** Offer "Opret 'X'" when nothing matches. Off for filters. */
    allowCreate?: boolean;
    /** What the trigger says; defaults to "Tag". */
    label?: ReactNode;
    triggerVariant?: 'outline' | 'ghost';
    /** Overrides the compact trigger, e.g. to match a toolbar's buttons. */
    triggerClassName?: string;
}

/**
 * Pick a tag from the firm's pool. Existing tags come first, grouped by
 * projekt; creating one is offered only once nothing matches — the defence
 * against near-duplicates (docs/cases-plan.md, decision 10).
 */
export default function TagPicker({ onPick, exclude = [], allowCreate = true, label, triggerVariant = 'outline', triggerClassName }: TagPickerProps) {
    const { t } = useTranslation('tags');
    const queryClient = useQueryClient();
    const { data: pool } = useTagPool();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [projectId, setProjectId] = useState<string>('');
    const [error, setError] = useState<string | null>(null);

    const trimmed = query.trim();
    const matches = usableTags(pool)
        .filter((tag) => !exclude.includes(tag.id))
        .filter((tag) => trimmed === '' || tagLabel(tag).toLowerCase().includes(trimmed.toLowerCase()));
    const exact = usableTags(pool).some((tag) => tag.name.toLowerCase() === trimmed.toLowerCase() && String(tag.projectId ?? '') === projectId);
    const openProjects = (pool?.projects ?? []).filter((project) => project.archivedAt === null);

    const create = useMutation({
        mutationFn: () => api.post<{ tag: TagRef }>('/api/tags', { name: trimmed, project_id: projectId === '' ? null : Number(projectId) }),
        onSuccess: ({ tag }) => {
            queryClient.invalidateQueries({ queryKey: ['tags'] });
            pick(tag);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.errors.name?.[0] ?? err.message);
            else throw err;
        },
    });

    function pick(tag: TagRef) {
        onPick(tag);
        setOpen(false);
        setQuery('');
        setError(null);
    }

    return (
        <Popover
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                if (!next) {
                    setQuery('');
                    setError(null);
                }
            }}
        >
            <PopoverTrigger asChild>
                <Button type="button" variant={triggerVariant} size="sm" className={cn('h-7 gap-1 px-2 text-xs', triggerClassName)}>
                    <Plus className="h-3 w-3" />
                    {label ?? t('tag')}
                </Button>
            </PopoverTrigger>
            <PopoverContent align="start" className="w-72 p-2">
                <Input
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={t('search_or_create')}
                    aria-label={t('search_or_create')}
                    autoFocus
                />

                <ul className="mt-2 max-h-60 overflow-y-auto text-sm" role="listbox" aria-label={t('tags')}>
                    {matches.map((tag) => (
                        <li key={tag.id}>
                            <button
                                type="button"
                                role="option"
                                aria-selected={false}
                                className="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left hover:bg-neutral-100 dark:hover:bg-neutral-800"
                                onClick={() => pick(tag)}
                            >
                                <span className={cn('h-2.5 w-2.5 shrink-0 rounded-full', tagDotClass(tag.color))} aria-hidden />
                                <span className="min-w-0 truncate">
                                    {tag.projectName && <span className="text-neutral-400">{tag.projectName} / </span>}
                                    {tag.name}
                                </span>
                            </button>
                        </li>
                    ))}
                    {matches.length === 0 && !(allowCreate && trimmed !== '') && <li className="px-2 py-1.5 text-neutral-500">{t('no_matches')}</li>}
                </ul>

                {allowCreate && trimmed !== '' && !exact && (
                    <div className="mt-2 space-y-2 border-t pt-2">
                        <select
                            value={projectId}
                            onChange={(e) => setProjectId(e.target.value)}
                            className="w-full rounded-md border bg-transparent px-2 py-1 text-sm"
                            aria-label={t('project')}
                        >
                            <option value="">{t('standalone')}</option>
                            {openProjects.map((project) => (
                                <option key={project.id} value={project.id}>
                                    {project.name}
                                </option>
                            ))}
                        </select>
                        <Button type="button" size="sm" className="w-full" disabled={create.isPending} onClick={() => create.mutate()}>
                            {t('create_tag', { name: trimmed })}
                        </Button>
                        {error && <p className="text-xs text-red-600">{error}</p>}
                    </div>
                )}
            </PopoverContent>
        </Popover>
    );
}
