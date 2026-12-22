import { api } from '@/api/client';
import { Button } from '@/components/ui/button';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import BroadcastEditor from '@/pages/broadcasts/editor';
import RecipientPicker, { emptyPicks, pickCount, picksBody } from '@/pages/broadcasts/recipient-picker';
import type { Audience, BroadcastDetail, BroadcastMessage, Picks, RecipientList } from '@/pages/broadcasts/types';
import { type BreadcrumbItem } from '@/types';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

const EMPTY_LIST: RecipientList = { audience: 'customers', placeholders: [], recipients: [], doubled: { customers: 0, max: 0 }, withoutCase: 0 };

/**
 * A new udsendelse, in two steps on one page: pick who it goes to, from
 * customers and open sager in any mix, then write the message
 * (`?step=message`). Nothing is saved on the way: it becomes a draft when
 * somebody saves it, or goes straight out when they send it.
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

    // "Send til gruppe" from a filtered list arrives on its list, with its tags.
    const tab: Audience = params.get('audience') === 'case_files' ? 'case_files' : 'customers';
    const [picks, setPicks] = useState<Picks>(emptyPicks);
    const count = pickCount(picks);

    // The picks live only on this page, so a reload of step two starts over.
    // Once started the editor stays mounted, hidden behind step one, and
    // keeps what was written.
    const [started, setStarted] = useState(false);
    const writing = started && params.get('step') === 'message';

    const body = picksBody(picks);
    const preview = useQuery({
        queryKey: ['broadcast-preview', body],
        queryFn: () => api.post<{ preview: RecipientList }>('/api/broadcasts/preview', body),
        enabled: writing,
        placeholderData: keepPreviousData,
        retry: false,
    });

    function goTo(step: 'recipients' | 'message') {
        setParams((current) => {
            const query = new URLSearchParams(current);
            if (step === 'message') query.set('step', step);
            else query.delete('step');
            return query;
        });
    }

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
            <div className="flex max-w-3xl flex-col gap-4 p-4" hidden={writing}>
                <h1 className="text-xl font-semibold">{t('new_broadcast')}</h1>

                <RecipientPicker
                    tab={tab}
                    onTabChange={(next) =>
                        setParams(
                            (current) => {
                                const query = new URLSearchParams(current);
                                query.set('audience', next);
                                return query;
                            },
                            { replace: true },
                        )
                    }
                    picks={picks}
                    onPicksChange={setPicks}
                />

                <div className="flex items-center gap-3">
                    <Button
                        disabled={count === 0}
                        onClick={() => {
                            setStarted(true);
                            goTo('message');
                        }}
                    >
                        {t('pick_continue', { count })}
                    </Button>
                    {count > 0 && (
                        <Button variant="ghost" onClick={() => setPicks(emptyPicks())}>
                            {t('pick_clear')}
                        </Button>
                    )}
                </div>
            </div>

            {started && (
                <div className="flex h-full flex-1 flex-col gap-6 p-4" hidden={!writing}>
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
                        onBack={() => goTo('recipients')}
                    />
                </div>
            )}
        </AppLayout>
    );
}
