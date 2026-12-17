import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import TagFilter, { useTagFilter } from '@/components/tags/tag-filter';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import type { Audience, BroadcastDetail } from '@/pages/broadcasts/types';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

interface CustomerRow {
    id: number;
    name: string;
    email: string | null;
}

/** One pickable row, whichever side the list is showing. */
interface Row {
    id: number;
    label: string;
    detail: string | null;
    /** Nobody to write to: picked anyway, it is listed as skipped. */
    noEmail: boolean;
    search: string;
}

/**
 * Step one of an udsendelse: pick who it goes to — customers, or open sager,
 * never both, so its placeholders always mean something. The list filters
 * by tag and by text; what is picked stays picked while the filters change,
 * so several searches can build one list. Making the draft freezes it; the
 * rest happens on the draft's own page.
 */
export default function BroadcastsNew() {
    const { t } = useTranslation('broadcasts');
    usePageTitle(t('new_broadcast'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/inbox/broadcasts' },
        { title: t('new_broadcast'), href: '/inbox/broadcasts/new' },
    ];
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [params, setParams] = useSearchParams();

    // "Send til gruppe" from a filtered list arrives with its side and tags.
    const audience: Audience = params.get('audience') === 'case_files' ? 'case_files' : 'customers';
    const { tagIds, query: tagQuery } = useTagFilter();
    const [search, setSearch] = useState('');
    const [picked, setPicked] = useState<Set<number>>(new Set());
    const [error, setError] = useState<string>();

    const { data: rows, isLoading } = useQuery({
        queryKey: ['broadcast-candidates', audience, tagIds],
        queryFn: async (): Promise<Row[]> => {
            if (audience === 'customers') {
                const { customers } = await api.get<{ customers: CustomerRow[] }>(`/api/customers?${tagQuery.slice(1)}`);
                return customers.map((customer) => ({
                    id: customer.id,
                    label: customer.name,
                    detail: customer.email,
                    noEmail: customer.email === null,
                    search: [customer.name, customer.email].filter(Boolean).join(' ').toLowerCase(),
                }));
            }
            const { caseFiles } = await api.get<{ caseFiles: CaseFile[] }>(`/api/cases?status=open${tagQuery}`);
            return caseFiles.map((caseFile) => ({
                id: caseFile.id,
                label: caseLabel(caseFile),
                detail: caseFile.customer.name,
                noEmail: false,
                search: [caseFile.title, caseFile.reference, caseFile.address, caseFile.customer.name].filter(Boolean).join(' ').toLowerCase(),
            }));
        },
    });

    const needle = search.trim().toLowerCase();
    const shown = (rows ?? []).filter((row) => needle === '' || row.search.includes(needle));
    const allShownPicked = shown.length > 0 && shown.every((row) => picked.has(row.id));

    function toggle(ids: number[], on: boolean) {
        setPicked((current) => {
            const next = new Set(current);
            ids.forEach((id) => (on ? next.add(id) : next.delete(id)));
            return next;
        });
    }

    function switchAudience(next: Audience) {
        if (next === audience) return;
        // A list is one side: what was picked on the other does not carry over.
        setPicked(new Set());
        setParams(
            (current) => {
                const query = new URLSearchParams(current);
                query.set('audience', next);
                return query;
            },
            { replace: true },
        );
    }

    const create = useMutation({
        mutationFn: () => api.post<{ broadcast: BroadcastDetail }>('/api/broadcasts', { audience, ids: [...picked] }),
        onSuccess: ({ broadcast }) => {
            queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
            navigate(`/inbox/broadcasts/${broadcast.id}`);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('ids') ?? err.fieldError('audience') ?? err.message);
            else throw err;
        },
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex max-w-3xl flex-col gap-4 p-4">
                <h1 className="text-xl font-semibold">{t('new_broadcast')}</h1>

                <div className="grid gap-1.5">
                    <Tabs value={audience} onValueChange={(next) => switchAudience(next as Audience)}>
                        <TabsList aria-label={t('field_audience')}>
                            <TabsTrigger value="customers">{t('audience_customers')}</TabsTrigger>
                            <TabsTrigger value="case_files">{t('audience_case_files')}</TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <p className="text-muted-foreground text-xs">{t(`audience_${audience}_help`)}</p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('pick_search')}
                        aria-label={t('pick_search')}
                        className="max-w-xs"
                    />
                    <TagFilter triggerClassName="h-10 px-3 text-sm" />
                </div>

                <div className="rounded-md border">
                    <div className="flex items-center gap-3 border-b px-3 py-2 text-sm">
                        <Checkbox
                            checked={allShownPicked}
                            disabled={shown.length === 0}
                            onCheckedChange={(checked) =>
                                toggle(
                                    shown.map((row) => row.id),
                                    checked === true,
                                )
                            }
                            aria-label={t('pick_all_shown')}
                        />
                        <span className="text-muted-foreground">{t('pick_shown', { count: shown.length })}</span>
                    </div>

                    {isLoading ? (
                        <div className="space-y-2 p-3">
                            <Skeleton className="h-5 w-1/2" />
                            <Skeleton className="h-5 w-2/3" />
                        </div>
                    ) : shown.length === 0 ? (
                        <p className="text-muted-foreground p-3 text-sm">{t(`pick_none_${audience}`)}</p>
                    ) : (
                        <ul className="max-h-[28rem] divide-y overflow-y-auto">
                            {shown.map((row) => (
                                <li key={row.id}>
                                    <label className="hover:bg-muted/50 flex cursor-pointer items-center gap-3 px-3 py-2 text-sm">
                                        <Checkbox
                                            checked={picked.has(row.id)}
                                            onCheckedChange={(checked) => toggle([row.id], checked === true)}
                                            aria-label={t('pick_row', { name: row.label })}
                                        />
                                        <span className="min-w-0 flex-1 truncate">{row.label}</span>
                                        <span className="text-muted-foreground truncate text-xs">
                                            {row.noEmail ? t('status_skipped') : row.detail}
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>

                <InputError message={error} />

                <div className="flex items-center gap-3">
                    <Button
                        disabled={picked.size === 0 || create.isPending}
                        onClick={() => {
                            setError(undefined);
                            create.mutate();
                        }}
                    >
                        {t('pick_continue', { count: picked.size })}
                    </Button>
                    {picked.size > 0 && (
                        <Button variant="ghost" onClick={() => setPicked(new Set())}>
                            {t('pick_clear')}
                        </Button>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
