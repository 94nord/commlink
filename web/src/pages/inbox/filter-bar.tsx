import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import TagFilter from '@/components/tags/tag-filter';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { filterParams, hasFilters, sameFilters, viewHref, type InboxFilters, type InboxView } from '@/pages/inbox/filters';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

/**
 * Above the inbox list: search (on the server — name, any address, case
 * number, message text), tags, channel and sag. A combination can be saved
 * as a visning for the whole firm; an open visning can be renamed, moved,
 * updated to what is on screen, or deleted (docs/cases-plan.md, slice 6).
 */
export default function FilterBar({ filters, view, views }: { filters: InboxFilters; view: InboxView | null; views: InboxView[] }) {
    const { t } = useTranslation('inbox');
    const [searchParams, setSearchParams] = useSearchParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    // Typed locally, sent once typing pauses: every keystroke a request
    // would be wasted, and the URL would fill the history with fragments.
    const [search, setSearch] = useState(filters.q ?? '');
    useEffect(() => setSearch(filters.q ?? ''), [filters.q]);
    useEffect(() => {
        if (search.trim() === (filters.q ?? '')) return;
        const timer = window.setTimeout(() => setParam('q', search.trim() || null), 300);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    function setParam(key: string, value: string | null) {
        const query = new URLSearchParams(searchParams);
        if (value === null) query.delete(key);
        else query.set(key, value);
        setSearchParams(query, { replace: true });
    }

    const [naming, setNaming] = useState<'new' | 'rename' | null>(null);
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const refresh = () => {
        queryClient.invalidateQueries({ queryKey: ['inbox-views'] });
        queryClient.invalidateQueries({ queryKey: ['conversations', 'counts'] });
    };

    const changed = view !== null && !sameFilters(view.filters, filters);

    const updateView = useMutation({
        mutationFn: (body: { name?: string; filters?: InboxFilters }) => api.patch<{ view: InboxView }>(`/api/inbox-views/${view!.id}`, body),
        onSuccess: ({ view: next }) => {
            refresh();
            navigate(viewHref(next), { replace: true });
        },
    });

    const reorder = useMutation({
        mutationFn: (ids: number[]) => api.post('/api/inbox-views/reorder', { ids }),
        onSuccess: refresh,
    });

    const remove = useMutation({
        mutationFn: () => api.delete(`/api/inbox-views/${view!.id}`),
        onSuccess: () => {
            refresh();
            setConfirmingDelete(false);
            // Back to the same list, no longer saved: status and filters stay.
            const query = filterParams(filters);
            if (filters.status !== 'awaiting') query.set('view', filters.status);
            navigate(`/inbox${query.size > 0 ? `?${query}` : ''}`, { replace: true });
        },
    });

    function move(by: -1 | 1) {
        const ids = views.map((item) => item.id);
        const at = ids.indexOf(view!.id);
        const to = at + by;
        if (to < 0 || to >= ids.length) return;
        [ids[at], ids[to]] = [ids[to], ids[at]];
        reorder.mutate(ids);
    }

    const at = view ? views.findIndex((item) => item.id === view.id) : -1;

    return (
        <div className="space-y-2 border-b p-2">
            <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('search_placeholder')}
                aria-label={t('search_placeholder')}
            />
            <div className="flex flex-wrap items-center gap-1.5">
                <TagFilter />
                <select
                    aria-label={t('filter_channel')}
                    value={filters.channel ?? ''}
                    onChange={(e) => setParam('channel', e.target.value || null)}
                    className="border-input bg-background h-8 rounded-md border px-2 text-sm"
                >
                    <option value="">{t('filter_channel_any')}</option>
                    <option value="sms">{t('channel_sms')}</option>
                    <option value="email">{t('channel_email')}</option>
                </select>
                <select
                    aria-label={t('filter_case')}
                    value={filters.case ?? ''}
                    onChange={(e) => setParam('case', e.target.value || null)}
                    className="border-input bg-background h-8 rounded-md border px-2 text-sm"
                >
                    <option value="">{t('filter_case_any')}</option>
                    <option value="has">{t('filter_case_has')}</option>
                    <option value="none">{t('filter_case_none')}</option>
                </select>

                <div className="ml-auto flex items-center gap-1">
                    {view === null && hasFilters(filters) && (
                        <Button size="sm" variant="outline" className="h-8" onClick={() => setNaming('new')}>
                            {t('save_view')}
                        </Button>
                    )}
                    {changed && (
                        <Button
                            size="sm"
                            variant="outline"
                            className="h-8"
                            disabled={updateView.isPending}
                            onClick={() => updateView.mutate({ filters })}
                        >
                            {t('update_view')}
                        </Button>
                    )}
                    {view && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="icon" variant="ghost" className="h-8 w-8" aria-label={t('view_actions', { name: view.name })}>
                                    <MoreHorizontal className="h-4 w-4" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem onSelect={() => setNaming('rename')}>{t('rename_view')}</DropdownMenuItem>
                                <DropdownMenuItem disabled={at <= 0} onSelect={() => move(-1)}>
                                    {t('move_view_up')}
                                </DropdownMenuItem>
                                <DropdownMenuItem disabled={at < 0 || at >= views.length - 1} onSelect={() => move(1)}>
                                    {t('move_view_down')}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="text-red-600" onSelect={() => setConfirmingDelete(true)}>
                                    {t('delete_view')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            </div>

            <NameDialog
                key={`${naming}:${view?.id ?? ''}`}
                open={naming !== null}
                onOpenChange={(open) => !open && setNaming(null)}
                initial={naming === 'rename' ? (view?.name ?? '') : ''}
                title={naming === 'rename' ? t('rename_view') : t('save_view')}
                onSave={async (name) => {
                    if (naming === 'rename') {
                        await updateView.mutateAsync({ name });
                    } else {
                        const { view: created } = await api.post<{ view: InboxView }>('/api/inbox-views', { name, filters });
                        refresh();
                        navigate(viewHref(created), { replace: true });
                    }
                    setNaming(null);
                }}
            />

            <ConfirmDialog
                open={confirmingDelete}
                onOpenChange={setConfirmingDelete}
                title={t('delete_view_title', { name: view?.name ?? '' })}
                description={t('delete_view_description')}
                confirmLabel={t('delete_view')}
                onConfirm={() => remove.mutate()}
                processing={remove.isPending}
            />
        </div>
    );
}

function NameDialog({
    open,
    onOpenChange,
    initial,
    title,
    onSave,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    initial: string;
    title: string;
    onSave: (name: string) => Promise<void>;
}) {
    const { t } = useTranslation(['inbox', 'common']);
    const [name, setName] = useState(initial);
    const [error, setError] = useState<string>();
    const [saving, setSaving] = useState(false);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form
                    className="space-y-4"
                    onSubmit={async (e) => {
                        e.preventDefault();
                        setSaving(true);
                        setError(undefined);
                        try {
                            await onSave(name.trim());
                        } catch (err) {
                            if (err instanceof ApiError) setError(err.fieldError('name') ?? err.message);
                            else throw err;
                        } finally {
                            setSaving(false);
                        }
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="view-name">{t('view_name')}</Label>
                        <Input id="view-name" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
                        <p className="text-muted-foreground text-xs">{t('view_shared_help')}</p>
                        <InputError message={error} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common:cancel')}
                        </Button>
                        <Button type="submit" disabled={saving || name.trim() === ''}>
                            {t('common:save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
