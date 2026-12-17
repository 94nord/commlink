import DataTable from '@/components/data-table/data-table';
import type { DataTableColumn } from '@/components/data-table/types';
import BulkTagBar from '@/components/tags/bulk-tag-bar';
import TagChip from '@/components/tags/tag-chip';
import TagFilter, { TagFilterChips, useTagFilter } from '@/components/tags/tag-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import CaseFormDialog from '@/pages/cases/case-form-dialog';
import { ProjectFilter, useProjectFilter } from '@/pages/cases/project-select';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { formatTimestamp } from '@/pages/inbox/shared';
import { type BreadcrumbItem } from '@/types';
import type { TFunction } from 'i18next';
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

    const [searchParams] = useSearchParams();
    const statusParam = searchParams.get('status') as StatusFilter | null;
    const status: StatusFilter = statusParam && STATUS_FILTERS.includes(statusParam) ? statusParam : 'open';

    const { tagIds, query: tagQuery } = useTagFilter();
    const { projectId, query: projectQuery } = useProjectFilter();
    const [selected, setSelected] = useState<number[]>([]);
    const columns = caseColumns(t);

    const [creating, setCreating] = useState(false);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">{t('heading')}</h1>
                    <Button onClick={() => setCreating(true)}>{t('new_case')}</Button>
                </div>

                <DataTable
                    queryKey="cases"
                    endpoint="/api/cases"
                    params={tagQuery + projectQuery}
                    columns={columns}
                    defaultSort={{ sort: 'updated', dir: 'desc' }}
                    views={{ param: 'status', options: STATUS_FILTERS.map((value) => ({ value, label: t(`filter_${value}`) })) }}
                    searchPlaceholder={t('search_placeholder')}
                    emptyText={tagIds.length > 0 || projectId !== null ? t('no_filter_matches') : t(`empty_${status}`)}
                    rowHref={(caseFile) => `/cases/${caseFile.id}`}
                    toolbarBelow={<TagFilterChips />}
                    bulkActions={<BulkTagBar type="case_file" ids={selected} onDone={() => setSelected([])} />}
                    toolbar={
                        <>
                            <ProjectFilter />
                            <TagFilter triggerClassName="h-10" />
                        </>
                    }
                    selection={{ selected, onChange: setSelected, label: (caseFile) => t('select_case', { name: caseLabel(caseFile) }) }}
                />

                <CaseFormDialog open={creating} onOpenChange={setCreating} onSaved={(saved) => navigate(`/cases/${saved.id}`)} />
            </div>
        </AppLayout>
    );
}

function caseColumns(t: TFunction): DataTableColumn<CaseFile>[] {
    return [
        {
            id: 'title',
            header: t('case_title'),
            cell: ({ row }) => (
                <span className="flex flex-wrap items-center gap-2">
                    <Link to={`/cases/${row.original.id}`} className="font-medium hover:underline" onClick={(e) => e.stopPropagation()}>
                        {caseLabel(row.original)}
                    </Link>
                    {row.original.status === 'closed' && <Badge variant="secondary">{t('status_closed')}</Badge>}
                </span>
            ),
            meta: { sortable: true, cardTitle: true },
        },
        { id: 'customer', header: t('customer'), cell: ({ row }) => row.original.customer.name, meta: { sortable: true } },
        { id: 'project', header: t('project'), cell: ({ row }) => row.original.project?.name, meta: { sortable: true } },
        { id: 'address', header: t('address'), cell: ({ row }) => row.original.address },
        {
            id: 'tags',
            header: t('tags'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.tags.map((tag) => (
                        <TagChip key={tag.id} tag={tag} />
                    ))}
                </div>
            ),
        },
        {
            id: 'updated',
            header: t('updated'),
            cell: ({ row }) => <span className="text-muted-foreground whitespace-nowrap">{formatTimestamp(row.original.updatedAt)}</span>,
            meta: { sortable: true },
        },
    ];
}
