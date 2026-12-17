import { api } from '@/api/client';
import BulkTagBar from '@/components/tags/bulk-tag-bar';
import SendToGroupButton from '@/components/tags/send-to-group-button';
import TagChip from '@/components/tags/tag-chip';
import TagFilter, { useTagFilter } from '@/components/tags/tag-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import CaseFormDialog from '@/pages/cases/case-form-dialog';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { type BreadcrumbItem } from '@/types';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';

type StatusFilter = 'open' | 'closed' | 'all';
const STATUS_FILTERS: readonly StatusFilter[] = ['open', 'closed', 'all'];

/**
 * Every sag in the firm, open ones first by default. Closed sager are a
 * filter away rather than mixed in: they are history, not work.
 */
export default function CasesIndex() {
    const { t } = useTranslation('cases');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/cases' }];
    const navigate = useNavigate();

    const [searchParams, setSearchParams] = useSearchParams();
    const statusParam = searchParams.get('status') as StatusFilter | null;
    const status: StatusFilter = statusParam && STATUS_FILTERS.includes(statusParam) ? statusParam : 'open';

    const { tagIds, query: tagQuery } = useTagFilter();
    const { data, isLoading } = useQuery({
        queryKey: ['cases', { status, tags: tagIds }],
        queryFn: () => api.get<{ caseFiles: CaseFile[] }>(`/api/cases?status=${status}${tagQuery}`),
    });
    const [selected, setSelected] = useState<number[]>([]);
    const caseFiles = data?.caseFiles ?? [];

    const [search, setSearch] = useState('');
    const trimmed = search.trim().toLowerCase();
    const filtered =
        trimmed === ''
            ? caseFiles
            : caseFiles.filter((caseFile) =>
                  [caseFile.title, caseFile.reference, caseFile.address, caseFile.customer.name]
                      .filter(Boolean)
                      .some((field) => field!.toLowerCase().includes(trimmed)),
              );

    const [creating, setCreating] = useState(false);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">{t('heading')}</h1>
                    <Button onClick={() => setCreating(true)}>{t('new_case')}</Button>
                </div>

                <div className="flex flex-wrap items-center gap-3">
                    <Tabs
                        value={status}
                        onValueChange={(next) =>
                            setSearchParams(
                                (current) => {
                                    const query = new URLSearchParams(current);
                                    if (next === 'open') query.delete('status');
                                    else query.set('status', next);
                                    return query;
                                },
                                { replace: true },
                            )
                        }
                    >
                        <TabsList>
                            {STATUS_FILTERS.map((value) => (
                                <TabsTrigger key={value} value={value}>
                                    {t(`filter_${value}`)}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('search_placeholder')}
                        aria-label={t('search_placeholder')}
                        className="max-w-sm"
                    />
                    <TagFilter />
                    <SendToGroupButton tagIds={tagIds} audience="case_files" />
                </div>

                <BulkTagBar type="case_file" ids={selected} onDone={() => setSelected([])} />

                {isLoading ? (
                    <CaseListSkeleton />
                ) : caseFiles.length === 0 ? (
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{tagIds.length > 0 ? t('no_tag_matches') : t(`empty_${status}`)}</p>
                ) : filtered.length === 0 ? (
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('no_search_matches', { query: search.trim() })}</p>
                ) : (
                    <ul className="divide-y rounded-xl border">
                        {filtered.map((caseFile) => (
                            <li key={caseFile.id} className="flex items-center gap-3 pl-4 hover:bg-neutral-50 dark:hover:bg-neutral-900">
                                <Checkbox
                                    checked={selected.includes(caseFile.id)}
                                    onCheckedChange={(checked) =>
                                        setSelected((current) => (checked ? [...current, caseFile.id] : current.filter((id) => id !== caseFile.id)))
                                    }
                                    aria-label={t('select_case', { name: caseLabel(caseFile) })}
                                />
                                <Link to={`/cases/${caseFile.id}`} className="block min-w-0 flex-1 py-4 pr-4">
                                    <div className="flex items-center gap-2">
                                        <p className="font-medium">{caseLabel(caseFile)}</p>
                                        {caseFile.status === 'closed' && <Badge variant="secondary">{t('status_closed')}</Badge>}
                                    </div>
                                    <p className="text-sm text-neutral-600 dark:text-neutral-400">
                                        {[caseFile.customer.name, caseFile.address].filter(Boolean).join(' · ')}
                                    </p>
                                    {caseFile.tags.length > 0 && (
                                        <div className="mt-1 flex flex-wrap gap-1">
                                            {caseFile.tags.map((tag) => (
                                                <TagChip key={tag.id} tag={tag} />
                                            ))}
                                        </div>
                                    )}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                <CaseFormDialog open={creating} onOpenChange={setCreating} onSaved={(saved) => navigate(`/cases/${saved.id}`)} />
            </div>
        </AppLayout>
    );
}

function CaseListSkeleton() {
    return (
        <ul className="divide-y rounded-xl border">
            {Array.from({ length: 5 }).map((_, i) => (
                <li key={i} className="p-4">
                    <Skeleton className="h-4 w-48" />
                    <Skeleton className="mt-2 h-3.5 w-64" />
                </li>
            ))}
        </ul>
    );
}
