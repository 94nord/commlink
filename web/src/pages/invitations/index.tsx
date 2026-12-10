import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import { formatDeadline } from './format';
import { type InvitationListItem, type InvitationStatus } from './types';

/**
 * Invitationer — docs/invitations-plan.md. Active (sent), drafts and closed
 * ones on their own tabs. A draft opens its form; a sent invitation gets its
 * own page in a later slice.
 */
export default function InvitationsIndex() {
    const { t, i18n } = useTranslation('invitations');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/invitations' }];
    const [status, setStatus] = useState<InvitationStatus>('sent');
    const { data, isLoading } = useQuery({
        queryKey: ['invitations', status],
        queryFn: () => api.get<{ invitations: InvitationListItem[] }>(`/api/invitations?status=${status}`),
    });
    const invitations = data?.invitations ?? [];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-center justify-between gap-4">
                    <h1 className="text-xl font-semibold">{t('heading')}</h1>
                    <Button asChild>
                        <Link to="/invitations/new">{t('new_invitation')}</Link>
                    </Button>
                </div>

                <Tabs value={status} onValueChange={(value) => setStatus(value as InvitationStatus)}>
                    <TabsList>
                        <TabsTrigger value="sent">{t('tab_active')}</TabsTrigger>
                        <TabsTrigger value="draft">{t('tab_drafts')}</TabsTrigger>
                        <TabsTrigger value="closed">{t('tab_closed')}</TabsTrigger>
                    </TabsList>
                </Tabs>

                {isLoading ? (
                    <Skeleton className="h-16 w-full rounded-xl" />
                ) : invitations.length === 0 ? (
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{t(`empty_${status}`)}</p>
                ) : (
                    <ul className="divide-y rounded-xl border" aria-label={t('heading')}>
                        {invitations.map((invitation) => {
                            const row = (
                                <div className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
                                    <div className="min-w-0">
                                        <p className="truncate font-medium">{invitation.title}</p>
                                        <p className="text-muted-foreground text-sm">
                                            {invitation.deadline_at
                                                ? t('deadline_short', {
                                                      date: formatDeadline(invitation.deadline_at, invitation.timezone, i18n.language),
                                                  })
                                                : t('no_deadline')}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        {invitation.failed_count > 0 && (
                                            <span className="text-destructive text-sm">{t('failed_count', { count: invitation.failed_count })}</span>
                                        )}
                                        {invitation.status !== 'draft' && (
                                            <span className="text-sm tabular-nums">
                                                {t('booked_of', { booked: invitation.booked_count, total: invitation.recipients_count })}
                                            </span>
                                        )}
                                        {invitation.status === 'draft' && (
                                            <span className="text-muted-foreground text-sm">
                                                {t('recipient_count', { count: invitation.recipients_count })}
                                            </span>
                                        )}
                                        <Badge variant={invitation.status === 'sent' ? 'default' : 'secondary'}>
                                            {t(`status_${invitation.status}`)}
                                        </Badge>
                                    </div>
                                </div>
                            );

                            return (
                                <li key={invitation.id}>
                                    {invitation.status === 'draft' ? (
                                        <Link to={`/invitations/${invitation.id}/edit`} className="hover:bg-muted/50 block">
                                            {row}
                                        </Link>
                                    ) : (
                                        row
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </AppLayout>
    );
}
