import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import BroadcastEditor, { RecipientCells } from '@/pages/broadcasts/editor';
import { picksBody } from '@/pages/broadcasts/recipient-picker';
import type { BroadcastDetail, BroadcastMessage, BroadcastRecipientRow } from '@/pages/broadcasts/types';
import { formatTimestamp } from '@/pages/inbox/shared';
import { type BreadcrumbItem } from '@/types';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router-dom';

/**
 * One udsendelse. A draft shows its frozen list — rows can be taken off,
 * and a person who would get two messages is pointed out — with the message
 * to write under it (decision 18). Sent, it is the record: who got it, who
 * answered, who failed, each a way into their conversation.
 */
export default function BroadcastsShow() {
    const { t } = useTranslation('broadcasts');
    const { id } = useParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const { data } = useQuery({
        queryKey: ['broadcasts', id],
        queryFn: () => api.get<{ broadcast: BroadcastDetail }>(`/api/broadcasts/${id}`),
    });
    const broadcast = data?.broadcast;

    usePageTitle(broadcast?.subject || t('title'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/inbox/broadcasts' },
        { title: broadcast ? broadcast.subject || t('untitled') : '…', href: `/inbox/broadcasts/${id}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                {broadcast &&
                    (broadcast.sentAt === null ? (
                        <Draft
                            key={broadcast.id}
                            broadcast={broadcast}
                            onChange={(next) => queryClient.setQueryData(['broadcasts', id], { broadcast: next })}
                            onGone={() => {
                                queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
                                navigate('/inbox/broadcasts');
                            }}
                        />
                    ) : (
                        <Sent broadcast={broadcast} />
                    ))}
            </div>
        </AppLayout>
    );
}

/** A saved draft: its rows change on the server at once, its words when saved. */
function Draft({ broadcast, onChange, onGone }: { broadcast: BroadcastDetail; onChange: (next: BroadcastDetail) => void; onGone: () => void }) {
    const queryClient = useQueryClient();
    const url = `/api/broadcasts/${broadcast.id}`;

    async function save(message: BroadcastMessage) {
        const { broadcast: next } = await api.patch<{ broadcast: BroadcastDetail }>(url, message);
        onChange(next);
    }

    return (
        <BroadcastEditor
            list={broadcast}
            draft={broadcast}
            save={save}
            send={async (message) => {
                // What is on screen is what goes out: saved first, then sent.
                await save(message);
                const { broadcast: next } = await api.post<{ broadcast: BroadcastDetail }>(`${url}/send`);
                onChange(next);
                queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
                queryClient.invalidateQueries({ queryKey: ['conversations'] });
            }}
            addRecipients={async (picks) => {
                const { broadcast: next } = await api.post<{ broadcast: BroadcastDetail }>(`${url}/recipients`, picksBody(picks));
                onChange(next);
            }}
            removeRecipient={async (row) => {
                const { broadcast: next } = await api.delete<{ broadcast: BroadcastDetail }>(`${url}/recipients/${row.id}`);
                onChange(next);
            }}
            discard={() => api.delete(url)}
            onDiscarded={onGone}
        />
    );
}

function Sent({ broadcast }: { broadcast: BroadcastDetail }) {
    const { t } = useTranslation('broadcasts');

    return (
        <>
            <div>
                <h1 className="text-xl font-semibold">{broadcast.subject}</h1>
                <p className="text-muted-foreground mt-1 text-sm">
                    {t(`audience_${broadcast.audience}`)}
                    {broadcast.tagName ? ` · ${broadcast.tagName}` : ''} · {t('sent_at', { when: formatTimestamp(broadcast.sentAt) })}
                    {broadcast.author ? ` · ${broadcast.author}` : ''}
                </p>
            </div>

            <div className="grid gap-6 xl:grid-cols-2">
                <section aria-labelledby="recipients-heading" className="space-y-2">
                    <h2 id="recipients-heading" className="text-sm font-semibold">
                        {t('recipients_sent_heading')}
                    </h2>
                    <ul className="divide-y rounded-xl border">
                        {broadcast.recipients.map((row) => {
                            const href =
                                row.conversationId === null
                                    ? null
                                    : `/inbox/${row.conversationId}${row.threadId !== null ? `?thread=${row.threadId}` : ''}`;
                            const cells = (
                                <>
                                    <RecipientCells row={row} />
                                    <RecipientStatus row={row} />
                                </>
                            );

                            return (
                                <li key={row.id}>
                                    {href ? (
                                        <Link to={href} className="hover:bg-muted/50 flex items-center gap-3 px-3 py-2 text-sm">
                                            {cells}
                                        </Link>
                                    ) : (
                                        <div className="flex items-center gap-3 px-3 py-2 text-sm">{cells}</div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </section>

                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">{t('field_message')}</h2>
                    <div className="rich-body rounded-xl border p-4 text-sm" dangerouslySetInnerHTML={{ __html: broadcast.bodyHtml ?? '' }} />
                </section>
            </div>
        </>
    );
}

function RecipientStatus({ row }: { row: BroadcastRecipientRow }) {
    const { t } = useTranslation('broadcasts');

    if (row.status === 'failed') {
        return (
            <span className="shrink-0 text-xs text-red-600" title={row.failure ?? undefined}>
                {t('status_failed')}
            </span>
        );
    }

    if (row.repliedAt) return <Badge>{t('status_replied')}</Badge>;

    return <span className="text-muted-foreground shrink-0 text-xs">{t(`status_${row.status}`)}</span>;
}
