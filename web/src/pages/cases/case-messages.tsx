import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatExact, formatTimestamp } from '@/pages/inbox/shared';
import { useQuery } from '@tanstack/react-query';
import { Mail, MessageSquare, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/** One thread about the sag, as the sag page lists it (server: CaseFileController::messages). */
export interface CaseThread {
    /** Null for messages that belong to no thread any more. */
    id: number | null;
    conversationId: number | null;
    addressType: string | null;
    address: string | null;
    subject: string | null;
    channel: string | null;
    /** The whole thread is linked to the sag, rather than some of its messages. */
    linked: boolean;
    messageCount: number;
    threadMessageCount: number;
    firstAt: string | null;
    lastAt: string | null;
    /** Who wrote last about the sag waits on the other: 'us' when the customer did. */
    awaiting: 'us' | 'customer' | null;
    last: { direction: 'inbound' | 'outbound'; body: string; author: string | null; sentAt: string } | null;
}

export interface CaseMessages {
    conversationId: number | null;
    summary: { threads: number; messages: number; lastContactAt: string | null; awaitingUs: number };
    threads: CaseThread[];
}

export function useCaseMessages(caseFileId: number | string | undefined) {
    return useQuery({
        queryKey: ['cases', String(caseFileId), 'messages'],
        queryFn: () => api.get<CaseMessages>(`/api/cases/${caseFileId}/messages`),
        enabled: caseFileId !== undefined,
    });
}

/**
 * Where "Send message" goes: the person's conversation with this sag set in
 * the composer, or — when they have never been written to — a new one.
 */
export function sendMessageHref(caseFile: { id: number; customer: { id: number; name: string } }, conversationId: number | null): string {
    if (conversationId !== null) return `/inbox/${conversationId}?case=${caseFile.id}`;

    const query = new URLSearchParams({ customerId: String(caseFile.customer.id), label: caseFile.customer.name, caseId: String(caseFile.id) });

    return `/inbox/new?${query}`;
}

/**
 * What has been said about the sag, one row per thread: who is waiting,
 * the last word, and the way into the inbox narrowed to that thread. A
 * summary line on top says where the sag stands without reading a row.
 */
export default function CaseMessagesCard({
    caseFile,
    data,
    canSend,
}: {
    caseFile: { id: number; customer: { id: number; name: string } };
    data: CaseMessages | undefined;
    canSend: boolean;
}) {
    const { t } = useTranslation('cases');

    return (
        <section aria-labelledby="case-messages-heading" className="rounded-xl border">
            <div className="flex items-center justify-between gap-2 border-b px-4 py-3">
                <div className="min-w-0">
                    <h2 id="case-messages-heading" className="text-sm font-semibold">
                        {t('threads_heading')}
                    </h2>
                    {data && data.summary.threads > 0 && (
                        <p className="text-muted-foreground text-xs">
                            {[
                                t('summary_threads', { count: data.summary.threads }),
                                data.summary.lastContactAt && t('summary_last_contact', { when: formatTimestamp(data.summary.lastContactAt) }),
                                data.summary.awaitingUs > 0 && t('summary_awaiting_us', { count: data.summary.awaitingUs }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    )}
                </div>
                {canSend && data && (
                    <Button asChild size="sm">
                        <Link to={sendMessageHref(caseFile, data.conversationId)}>
                            <Send className="h-4 w-4" aria-hidden />
                            {t('send_message')}
                        </Link>
                    </Button>
                )}
            </div>

            {data && data.threads.length === 0 && <p className="text-muted-foreground px-4 py-6 text-sm">{t('messages_empty')}</p>}

            {data && data.threads.length > 0 && (
                <ul className="divide-y">
                    {data.threads.map((thread) => (
                        <li key={thread.id ?? 'loose'}>
                            <ThreadRow thread={thread} customerName={caseFile.customer.name} />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function ThreadRow({ thread, customerName }: { thread: CaseThread; customerName: string }) {
    const { t } = useTranslation('cases');
    const isEmail = (thread.addressType ?? thread.channel) === 'email';
    const title =
        thread.id === null
            ? t('thread_loose')
            : thread.subject ||
              (thread.addressType === 'phone' && thread.address
                  ? t('thread_sms', { address: thread.address })
                  : (thread.address ?? t('thread_untitled')));
    const href = thread.conversationId === null ? null : `/inbox/${thread.conversationId}${thread.id !== null ? `?thread=${thread.id}` : ''}`;
    const who = thread.last ? (thread.last.direction === 'outbound' ? (thread.last.author ?? t('message_from_firm')) : customerName) : null;

    const inner = (
        <>
            <span className="text-muted-foreground mt-0.5 shrink-0">
                {isEmail ? <Mail className="h-4 w-4" aria-hidden /> : <MessageSquare className="h-4 w-4" aria-hidden />}
            </span>
            <span className="min-w-0 flex-1">
                <span className="flex items-center gap-2">
                    <span className="truncate text-sm font-medium">{title}</span>
                    {thread.awaiting === 'us' && (
                        <Badge className="shrink-0 border-transparent bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">
                            {t('awaiting_us')}
                        </Badge>
                    )}
                    {thread.awaiting === 'customer' && (
                        <Badge variant="outline" className="text-muted-foreground shrink-0">
                            {t('awaiting_customer')}
                        </Badge>
                    )}
                    {thread.lastAt && (
                        <time
                            className="text-muted-foreground ml-auto shrink-0 text-xs tabular-nums"
                            dateTime={thread.lastAt}
                            title={formatExact(thread.lastAt)}
                        >
                            {formatTimestamp(thread.lastAt)}
                        </time>
                    )}
                </span>
                {thread.last && (
                    <span className="mt-0.5 line-clamp-1 text-sm">
                        <span className="text-muted-foreground">{who}: </span>
                        {thread.last.body}
                    </span>
                )}
                <span className="text-muted-foreground mt-0.5 block text-xs">
                    {[
                        !thread.linked && thread.threadMessageCount > thread.messageCount
                            ? t('thread_partial', { count: thread.messageCount, total: thread.threadMessageCount })
                            : t('thread_count', { count: thread.messageCount }),
                        thread.firstAt && t('thread_started', { when: formatTimestamp(thread.firstAt) }),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </span>
        </>
    );

    return href ? (
        <Link to={href} className="hover:bg-muted/50 flex gap-3 px-4 py-3">
            {inner}
        </Link>
    ) : (
        <div className="flex gap-3 px-4 py-3">{inner}</div>
    );
}
