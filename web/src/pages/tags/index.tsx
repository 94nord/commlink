import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { TAG_COLORS, tagDotClass, type TagColor } from '@/components/tags/colors';
import { useTagPool, type PoolProject, type PoolTag } from '@/components/tags/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal } from 'lucide-react';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';

type Editing =
    | { kind: 'new-project' }
    | { kind: 'rename-project'; project: PoolProject }
    | { kind: 'new-tag'; projectId: number | null }
    | { kind: 'rename-tag'; tag: PoolTag; projectId: number | null }
    | { kind: 'merge-tag'; tag: PoolTag };

type Confirming = { kind: 'delete-project'; project: PoolProject } | { kind: 'delete-tag'; tag: PoolTag };

/**
 * The firm's tag pool: projekter with their tags, standalone tags, and the
 * archived projekter folded away. Renaming, merging and archiving live here
 * — this is where a pool that has grown untidy gets tidied.
 */
export default function TagsIndex() {
    const { t } = useTranslation('tags');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('corporation', { ns: 'nav' }), href: '/corporation' },
        { title: t('title'), href: '/corporation/tags' },
    ];
    const queryClient = useQueryClient();
    const { data: pool } = useTagPool();
    const [editing, setEditing] = useState<Editing | null>(null);
    const [confirming, setConfirming] = useState<Confirming | null>(null);
    const [showArchived, setShowArchived] = useState(false);

    const refresh = () => {
        queryClient.invalidateQueries({ queryKey: ['tags'] });
        queryClient.invalidateQueries({ queryKey: ['customers'] });
        queryClient.invalidateQueries({ queryKey: ['cases'] });
    };

    const projectAction = useMutation({
        mutationFn: ({ id, action }: { id: number; action: 'archive' | 'reopen' }) => api.post(`/api/projects/${id}/${action}`),
        onSuccess: refresh,
    });

    const remove = useMutation({
        mutationFn: (target: Confirming) =>
            target.kind === 'delete-project' ? api.delete(`/api/projects/${target.project.id}`) : api.delete(`/api/tags/${target.tag.id}`),
        onSuccess: () => {
            refresh();
            setConfirming(null);
        },
    });

    const openProjects = (pool?.projects ?? []).filter((project) => project.archivedAt === null);
    const archivedProjects = (pool?.projects ?? []).filter((project) => project.archivedAt !== null);
    const allTags = [
        ...(pool?.projects ?? []).flatMap((project) => project.tags.map((tag) => ({ ...tag, projectName: project.name }))),
        ...(pool?.tags ?? []).map((tag) => ({ ...tag, projectName: null })),
    ];

    const tagRow = (tag: PoolTag, projectId: number | null) => (
        <li key={tag.id} className="flex items-center justify-between gap-2 py-1.5 text-sm">
            <span>
                <span className={cn('mr-1.5 inline-block h-2.5 w-2.5 rounded-full align-middle', tagDotClass(tag.color))} aria-hidden />
                <span>{tag.name}</span> <span className="text-neutral-400">· {t('usage', { count: tag.usage })}</span>
            </span>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="ghost" size="icon" className="h-7 w-7" aria-label={t('tag_actions', { tag: tag.name })}>
                        <MoreHorizontal className="h-4 w-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={() => setEditing({ kind: 'rename-tag', tag, projectId })}>{t('rename')}</DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setEditing({ kind: 'merge-tag', tag })}>{t('merge_into')}</DropdownMenuItem>
                    <DropdownMenuItem className="text-red-600" onSelect={() => setConfirming({ kind: 'delete-tag', tag })}>
                        {t('delete', { ns: 'common' })}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </li>
    );

    const projectCard = (project: PoolProject) => (
        <section key={project.id} className="rounded-xl border p-4" aria-label={project.name}>
            <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <h2 className="font-medium">{project.name}</h2>
                    {project.archivedAt && <Badge variant="secondary">{t('archived')}</Badge>}
                </div>
                <div className="flex items-center gap-1">
                    {!project.archivedAt && (
                        <Button variant="ghost" size="sm" onClick={() => setEditing({ kind: 'new-tag', projectId: project.id })}>
                            {t('new_tag')}
                        </Button>
                    )}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="icon" className="h-8 w-8" aria-label={t('project_actions', { project: project.name })}>
                                <MoreHorizontal className="h-4 w-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem onSelect={() => setEditing({ kind: 'rename-project', project })}>{t('rename')}</DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() => projectAction.mutate({ id: project.id, action: project.archivedAt ? 'reopen' : 'archive' })}
                            >
                                {project.archivedAt ? t('reopen_project') : t('archive_project')}
                            </DropdownMenuItem>
                            <DropdownMenuItem className="text-red-600" onSelect={() => setConfirming({ kind: 'delete-project', project })}>
                                {t('delete', { ns: 'common' })}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </div>
            {project.tags.length === 0 ? (
                <p className="mt-1 text-sm text-neutral-500">{t('project_has_no_tags')}</p>
            ) : (
                <ul className="mt-1 divide-y">{project.tags.map((tag) => tagRow(tag, project.id))}</ul>
            )}
        </section>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full max-w-3xl flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">{t('title')}</h1>
                        <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('description')}</p>
                    </div>
                    <Button onClick={() => setEditing({ kind: 'new-project' })}>{t('new_project')}</Button>
                </div>

                {openProjects.map(projectCard)}

                <section className="rounded-xl border p-4" aria-label={t('standalone_tags')}>
                    <div className="flex items-center justify-between">
                        <h2 className="font-medium">{t('standalone_tags')}</h2>
                        <Button variant="ghost" size="sm" onClick={() => setEditing({ kind: 'new-tag', projectId: null })}>
                            {t('new_tag')}
                        </Button>
                    </div>
                    {(pool?.tags ?? []).length === 0 ? (
                        <p className="mt-1 text-sm text-neutral-500">{t('no_standalone_tags')}</p>
                    ) : (
                        <ul className="mt-1 divide-y">{pool!.tags.map((tag) => tagRow(tag, null))}</ul>
                    )}
                </section>

                {archivedProjects.length > 0 && (
                    <div>
                        <Button variant="ghost" size="sm" onClick={() => setShowArchived(!showArchived)}>
                            {showArchived ? t('hide_archived') : t('show_archived', { count: archivedProjects.length })}
                        </Button>
                        {showArchived && <div className="mt-2 flex flex-col gap-4">{archivedProjects.map(projectCard)}</div>}
                    </div>
                )}

                {editing && <EditDialog editing={editing} allTags={allTags} onClose={() => setEditing(null)} onSaved={refresh} />}

                <ConfirmDialog
                    open={confirming !== null}
                    onOpenChange={(open) => !open && setConfirming(null)}
                    title={
                        confirming?.kind === 'delete-project'
                            ? t('delete_project_title', { name: confirming.project.name })
                            : confirming
                              ? t('delete_tag_title', { name: confirming.tag.name })
                              : ''
                    }
                    description={confirming?.kind === 'delete-project' ? t('delete_project_description') : t('delete_tag_description')}
                    onConfirm={() => confirming && remove.mutate(confirming)}
                    processing={remove.isPending}
                />
            </div>
        </AppLayout>
    );
}

function EditDialog({
    editing,
    allTags,
    onClose,
    onSaved,
}: {
    editing: Editing;
    allTags: (PoolTag & { projectName: string | null })[];
    onClose: () => void;
    onSaved: () => void;
}) {
    const { t } = useTranslation('tags');
    const initialName = editing.kind === 'rename-project' ? editing.project.name : editing.kind === 'rename-tag' ? editing.tag.name : '';
    const [name, setName] = useState(initialName);
    // A new tag left on null gets the least-used colour from the server.
    const [color, setColor] = useState<TagColor | null>(editing.kind === 'rename-tag' ? editing.tag.color : null);
    const [into, setInto] = useState('');
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    const save = useMutation({
        mutationFn: () => {
            switch (editing.kind) {
                case 'new-project':
                    return api.post('/api/projects', { name });
                case 'rename-project':
                    return api.patch(`/api/projects/${editing.project.id}`, { name });
                case 'new-tag':
                    return api.post('/api/tags', { name, project_id: editing.projectId, ...(color ? { color } : {}) });
                case 'rename-tag':
                    return api.patch(`/api/tags/${editing.tag.id}`, { name, project_id: editing.projectId, ...(color ? { color } : {}) });
                case 'merge-tag':
                    return api.post(`/api/tags/${editing.tag.id}/merge`, { into: Number(into) });
            }
        },
        onSuccess: () => {
            onSaved();
            onClose();
        },
        onError: (err) => {
            if (err instanceof ApiError) setErrors(err.errors);
            else throw err;
        },
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        save.mutate();
    };

    const title = {
        'new-project': t('new_project'),
        'rename-project': t('rename_project'),
        'new-tag': t('new_tag'),
        'rename-tag': t('rename_tag'),
        'merge-tag': editing.kind === 'merge-tag' ? t('merge_title', { name: editing.tag.name }) : '',
    }[editing.kind];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    {editing.kind === 'merge-tag' ? (
                        <div className="grid gap-2">
                            <Label htmlFor="merge-into">{t('merge_into')}</Label>
                            <select
                                id="merge-into"
                                value={into}
                                onChange={(e) => setInto(e.target.value)}
                                className="rounded-md border bg-transparent px-3 py-2 text-sm"
                            >
                                <option value="" disabled>
                                    {t('pick_a_tag')}
                                </option>
                                {allTags
                                    .filter((tag) => tag.id !== editing.tag.id)
                                    .map((tag) => (
                                        <option key={tag.id} value={tag.id}>
                                            {tag.projectName ? `${tag.projectName} / ${tag.name}` : tag.name}
                                        </option>
                                    ))}
                            </select>
                            <p className="text-sm text-neutral-500">{t('merge_hint')}</p>
                            <InputError message={errors.into?.[0]} />
                        </div>
                    ) : (
                        <div className="grid gap-2">
                            <Label htmlFor="tag-name">{t('name')}</Label>
                            <Input id="tag-name" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
                            <InputError message={errors.name?.[0]} />
                        </div>
                    )}
                    {(editing.kind === 'new-tag' || editing.kind === 'rename-tag') && (
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">{t('color')}</legend>
                            <div className="flex flex-wrap gap-2">
                                {TAG_COLORS.map((option) => (
                                    <button
                                        key={option}
                                        type="button"
                                        aria-label={t(`color_${option}`)}
                                        aria-pressed={color === option}
                                        onClick={() => setColor(option)}
                                        className={cn(
                                            'h-7 w-7 rounded-full ring-offset-2 ring-offset-white transition dark:ring-offset-neutral-950',
                                            tagDotClass(option),
                                            color === option ? 'ring-2 ring-neutral-900 dark:ring-neutral-100' : 'hover:scale-110',
                                        )}
                                    />
                                ))}
                            </div>
                            {color === null && <p className="text-muted-foreground text-xs">{t('color_auto')}</p>}
                            <InputError message={errors.color?.[0]} />
                        </fieldset>
                    )}
                    <div className="flex justify-end gap-3">
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('cancel', { ns: 'common' })}
                        </Button>
                        <Button disabled={save.isPending || (editing.kind === 'merge-tag' && into === '')}>
                            {editing.kind === 'merge-tag' ? t('merge') : t('save', { ns: 'common' })}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
