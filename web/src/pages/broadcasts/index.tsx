import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import type { BroadcastSummary } from '@/pages/broadcasts/types';
import { formatTimestamp } from '@/pages/inbox/shared';
import { type BreadcrumbItem } from '@/types';
import { useQuery } from '@tanstack/react-query';
import { Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * Every udsendelse: drafts first, then what went out, with how many got it,
 * answered and failed (docs/cases-plan.md, slice 5).
 */
export default function BroadcastsIndex() {
    const { t } = useTranslation('broadcasts');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/inbox/broadcasts' }];

    const { data, isLoading } = useQuery({
        queryKey: ['broadcasts'],
        queryFn: () => api.get<{ broadcasts: BroadcastSummary[] }>('/api/broadcasts'),
    });
    const broadcasts = data?.broadcasts ?? [];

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

                {isLoading ? (
                    <Skeleton className="h-24 w-full" />
                ) : broadcasts.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('empty')}</p>
                ) : (
                    <ul className="divide-y rounded-xl border">
                        {broadcasts.map((broadcast) => (
                            <li key={broadcast.id}>
                                <Link
                                    to={`/inbox/broadcasts/${broadcast.id}`}
                                    className="hover:bg-muted/50 flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-medium">{broadcast.subject || t('untitled')}</span>
                                        <span className="text-muted-foreground block text-xs">
                                            {t(`audience_${broadcast.audience}`)}
                                            {broadcast.tagName ? ` · ${broadcast.tagName}` : ''}
                                        </span>
                                    </span>
                                    {broadcast.sentAt === null ? (
                                        <Badge variant="secondary">{t('draft')}</Badge>
                                    ) : (
                                        <span className="text-muted-foreground flex gap-3 text-xs tabular-nums">
                                            <span>{t('count_sent', { count: broadcast.counts?.sent ?? 0 })}</span>
                                            <span>{t('count_replied', { count: broadcast.counts?.replied ?? 0 })}</span>
                                            {(broadcast.counts?.failed ?? 0) > 0 && (
                                                <span className="text-red-600">{t('count_failed', { count: broadcast.counts?.failed ?? 0 })}</span>
                                            )}
                                            <span>{formatTimestamp(broadcast.sentAt)}</span>
                                        </span>
                                    )}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </AppLayout>
    );
}
