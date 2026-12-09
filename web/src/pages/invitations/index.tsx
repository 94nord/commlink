import { api } from '@/api/client';
import { Skeleton } from '@/components/ui/skeleton';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

/**
 * Invitationer — docs/invitations-plan.md. Only the list exists so far, and
 * it is empty until slice 3 lets an invitation be created.
 */
export default function InvitationsIndex() {
    const { t } = useTranslation('invitations');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/invitations' }];
    const { data, isLoading } = useQuery({
        queryKey: ['invitations'],
        queryFn: () => api.get<{ invitations: unknown[] }>('/api/invitations'),
    });
    const invitations = data?.invitations ?? [];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <h1 className="text-xl font-semibold">{t('heading')}</h1>

                {isLoading ? (
                    <Skeleton className="h-16 w-full rounded-xl" />
                ) : invitations.length === 0 ? (
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('empty_list')}</p>
                ) : null}
            </div>
        </AppLayout>
    );
}
