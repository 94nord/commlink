import { api } from '@/api/client';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import BroadcastEditor from '@/pages/broadcasts/editor';
import { emptyPicks, pickCount, picksBody } from '@/pages/broadcasts/recipient-picker';
import type { Audience, BroadcastDetail, BroadcastMessage, Picks, RecipientList } from '@/pages/broadcasts/types';
import { type BreadcrumbItem } from '@/types';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

const EMPTY_LIST: RecipientList = { audience: 'customers', placeholders: [], recipients: [], doubled: { customers: 0, max: 0 }, withoutCase: 0 };

/**
 * A new udsendelse: the message, and who gets it, picked from customers and
 * open sager in the panel beside it. Nothing is saved on the way: it becomes
 * a draft when somebody saves it, or goes straight out when they send it.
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
    const [params] = useSearchParams();

    // "Send til gruppe" from a filtered list: the panel to pick from opens at
    // once, on that list, with its tags.
    const audience: Audience = params.get('audience') === 'case_files' ? 'case_files' : 'customers';
    const pickFrom = params.has('tag') ? audience : undefined;
    const [picks, setPicks] = useState<Picks>(emptyPicks);
    const count = pickCount(picks);

    const body = picksBody(picks);
    const preview = useQuery({
        queryKey: ['broadcast-preview', body],
        queryFn: () => api.post<{ preview: RecipientList }>('/api/broadcasts/preview', body),
        placeholderData: keepPreviousData,
        retry: false,
    });

    async function create(message: BroadcastMessage, send: boolean): Promise<() => void> {
        const { broadcast } = await api.post<{ broadcast: BroadcastDetail }>('/api/broadcasts', { ...body, ...message, send });
        queryClient.setQueryData(['broadcasts', String(broadcast.id)], { broadcast });
        queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
        if (send) queryClient.invalidateQueries({ queryKey: ['conversations'] });
        // Replaces this page in the history: going back must not offer to
        // make the same broadcast again.
        return () => navigate(`/inbox/broadcasts/${broadcast.id}`, { replace: true });
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <BroadcastEditor
                    list={preview.data?.preview ?? EMPTY_LIST}
                    listPending={preview.isPending || preview.isPlaceholderData}
                    listError={preview.error?.message}
                    unsavedList={count > 0}
                    save={(message) => create(message, false)}
                    send={(message) => create(message, true)}
                    addRecipients={async (added) =>
                        setPicks((current) => ({
                            customers: new Set([...current.customers, ...added.customers]),
                            caseFiles: new Set([...current.caseFiles, ...added.caseFiles]),
                        }))
                    }
                    removeRecipient={async (row) =>
                        setPicks((current) => {
                            const next = { customers: new Set(current.customers), caseFiles: new Set(current.caseFiles) };
                            if (row.caseFile) next.caseFiles.delete(row.caseFile.id);
                            else next.customers.delete(row.customer.id);
                            return next;
                        })
                    }
                    pickFrom={pickFrom}
                />
            </div>
        </AppLayout>
    );
}
