import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import DataTable from '@/components/data-table/data-table';
import type { DataTableColumn } from '@/components/data-table/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import type { BroadcastSummary } from '@/pages/broadcasts/types';
import { formatTimestamp } from '@/pages/inbox/shared';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { MoreHorizontal, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

const STATUS_TABS = ['all', 'draft', 'sent'] as const;

/**
 * Every udsendelse, behind tabs — Alle, Kladder, Sendt (`?status=`).
 * Under Alle, drafts come first, then what went out, with how many got it,
 * answered and failed (docs/cases-plan.md, slice 5). A draft can be deleted
 * from its row; a sent one is a record and can only be opened.
 */
export default function BroadcastsIndex() {
    const { t } = useTranslation('broadcasts');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/inbox/broadcasts' }];
    const queryClient = useQueryClient();
    const [deleting, setDeleting] = useState<BroadcastSummary | null>(null);
    const [deleteError, setDeleteError] = useState<string>();

    const discard = useMutation({
        mutationFn: (id: number) => api.delete(`/api/broadcasts/${id}`),
        onError: (err) => {
            // E.g. somebody else sent it meanwhile.
            if (err instanceof ApiError) setDeleteError(err.fieldError('broadcast') ?? err.message);
            else throw err;
        },
        onSettled: () => {
            setDeleting(null);
            return queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
        },
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-center justify-between gap-2">
                    <h1 className="text-xl font-semibold">{t('heading')}</h1>
                    <Button asChild>
                        <Link to="/inbox/broadcasts/new">
                            <Send className="h-4 w-4" aria-hidden />
                            {t('new_broadcast')}
                        </Link>
                    </Button>
                </div>

                {deleteError && <p className="text-sm text-red-600 dark:text-red-400">{deleteError}</p>}

                <DataTable
                    queryKey="broadcasts"
                    endpoint="/api/broadcasts"
                    columns={broadcastColumns(t, (broadcast) => {
                        setDeleteError(undefined);
                        setDeleting(broadcast);
                    })}
                    defaultSort={{ sort: 'sent', dir: 'desc' }}
                    views={{ param: 'status', options: STATUS_TABS.map((value) => ({ value, label: t(`tab_${value}`) })) }}
                    searchPlaceholder={t('search_placeholder')}
                    emptyText={t('empty')}
                    rowHref={(broadcast) => `/inbox/broadcasts/${broadcast.id}`}
                />

                <ConfirmDialog
                    open={deleting !== null}
                    onOpenChange={(open) => {
                        if (!open) setDeleting(null);
                    }}
                    title={t('delete_title')}
                    description={deleting?.subject || t('untitled')}
                    confirmLabel={t('delete', { ns: 'common' })}
                    onConfirm={() => deleting && discard.mutate(deleting.id)}
                    processing={discard.isPending}
                />
            </div>
        </AppLayout>
    );
}

function broadcastColumns(t: TFunction, onDelete: (broadcast: BroadcastSummary) => void): DataTableColumn<BroadcastSummary>[] {
    const count = (value: number | undefined, className?: string) => <span className={className}>{value ?? 0}</span>;

    return [
        {
            id: 'subject',
            header: t('field_subject'),
            cell: ({ row: { original: broadcast } }) => (
                <span>
                    <Link to={`/inbox/broadcasts/${broadcast.id}`} className="block font-medium hover:underline" onClick={(e) => e.stopPropagation()}>
                        {broadcast.subject || t('untitled')}
                    </Link>
                    <span className="text-muted-foreground block text-xs">
                        {t(`audience_${broadcast.audience}`)}
                        {broadcast.tagName ? ` · ${broadcast.tagName}` : ''}
                    </span>
                </span>
            ),
            meta: { sortable: true, cardTitle: true },
        },
        {
            id: 'sent',
            header: t('col_sent'),
            cell: ({ row: { original: broadcast } }) =>
                broadcast.sentAt === null ? (
                    <Badge variant="secondary">{t('draft')}</Badge>
                ) : (
                    <span className="whitespace-nowrap">{formatTimestamp(broadcast.sentAt)}</span>
                ),
            meta: { sortable: true },
        },
        {
            id: 'recipients',
            header: t('col_recipients'),
            cell: ({ row }) => count(row.original.counts?.recipients),
            meta: { className: 'text-right tabular-nums' },
        },
        {
            id: 'replied',
            header: t('col_replied'),
            cell: ({ row }) => (row.original.sentAt === null ? null : count(row.original.counts?.replied)),
            meta: { className: 'text-right tabular-nums' },
        },
        {
            id: 'failed',
            header: t('col_failed'),
            cell: ({ row }) =>
                row.original.sentAt === null
                    ? null
                    : count(row.original.counts?.failed, (row.original.counts?.failed ?? 0) > 0 ? 'text-red-600' : undefined),
            meta: { className: 'text-right tabular-nums' },
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row: { original: broadcast } }) => (
                // The menu's clicks bubble here through React, even from its
                // portal; they must not also open the row.
                <div className="flex justify-end" onClick={(e) => e.stopPropagation()}>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="-my-1.5 h-8 w-8"
                                aria-label={t('row_actions', { subject: broadcast.subject || t('untitled') })}
                            >
                                <MoreHorizontal className="h-4 w-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem asChild>
                                <Link to={`/inbox/broadcasts/${broadcast.id}`}>{t('open')}</Link>
                            </DropdownMenuItem>
                            {broadcast.sentAt === null && (
                                <DropdownMenuItem className="text-red-600" onSelect={() => onDelete(broadcast)}>
                                    {t('delete', { ns: 'common' })}
                                </DropdownMenuItem>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            ),
            meta: { className: 'w-12' },
        },
    ];
}
