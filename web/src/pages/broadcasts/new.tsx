import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import RecipientPicker, { emptyPicks, pickCount, picksBody } from '@/pages/broadcasts/recipient-picker';
import type { Audience, BroadcastDetail, Picks } from '@/pages/broadcasts/types';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

/**
 * Step one of an udsendelse: pick who it goes to, from customers and open
 * sager in any mix. Making the draft freezes the list; the rest — more
 * people, the message, sending — happens on the draft's own page.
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
    const [error, setError] = useState<string>();
    const count = pickCount(picks);

    const create = useMutation({
        mutationFn: () => api.post<{ broadcast: BroadcastDetail }>('/api/broadcasts', picksBody(picks)),
        onSuccess: ({ broadcast }) => {
            queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
            navigate(`/inbox/broadcasts/${broadcast.id}`);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('ids') ?? err.message);
            else throw err;
        },
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex max-w-3xl flex-col gap-4 p-4">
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

                <InputError message={error} />

                <div className="flex items-center gap-3">
                    <Button
                        disabled={count === 0 || create.isPending}
                        onClick={() => {
                            setError(undefined);
                            create.mutate();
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
        </AppLayout>
    );
}
