import { api } from '@/api/client';
import { Button } from '@/components/ui/button';
import { formatExact, formatTimestamp } from '@/pages/inbox/shared';
import { useQuery } from '@tanstack/react-query';
import { ArrowDownLeft, ArrowUpRight, Mail, MessageSquare, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/** A message as the sag page lists it (server: CaseFileController::messages). */
export interface CaseMessage {
    id: number;
    conversationId: number | null;
    threadId: number | null;
    channel: string | null;
    direction: 'inbound' | 'outbound';
    body: string;
    sentAt: string;
    author: string | null;
}

export interface CaseMessages {
    conversationId: number | null;
    messages: CaseMessage[];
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
 * Every message about the sag, across channels, newest first — each one a
 * way into the conversation it lives in (docs/cases-plan.md, slice 3).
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
                <h2 id="case-messages-heading" className="text-sm font-semibold">
                    {t('messages_heading')}
                </h2>
                {canSend && data && (
                    <Button asChild size="sm">
                        <Link to={sendMessageHref(caseFile, data.conversationId)}>
                            <Send className="h-4 w-4" aria-hidden />
                            {t('send_message')}
                        </Link>
                    </Button>
                )}
            </div>

            {data && data.messages.length === 0 && <p className="text-muted-foreground px-4 py-6 text-sm">{t('messages_empty')}</p>}

            {data && data.messages.length > 0 && (
                <ul className="divide-y">
                    {data.messages.map((message) => {
                        const href =
                            message.conversationId === null
                                ? null
                                : `/inbox/${message.conversationId}${message.threadId !== null ? `?thread=${message.threadId}` : ''}`;
                        const inner = (
                            <>
                                <span className="text-muted-foreground mt-0.5 shrink-0">
                                    {message.channel === 'email' ? (
                                        <Mail className="h-4 w-4" aria-hidden />
                                    ) : (
                                        <MessageSquare className="h-4 w-4" aria-hidden />
                                    )}
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="text-muted-foreground flex items-center gap-1 text-xs">
                                        {message.direction === 'outbound' ? (
                                            <ArrowUpRight className="h-3 w-3" aria-hidden />
                                        ) : (
                                            <ArrowDownLeft className="h-3 w-3" aria-hidden />
                                        )}
                                        {message.direction === 'outbound' ? (message.author ?? t('message_from_firm')) : caseFile.customer.name}
                                        <time className="ml-auto tabular-nums" dateTime={message.sentAt} title={formatExact(message.sentAt)}>
                                            {formatTimestamp(message.sentAt)}
                                        </time>
                                    </span>
                                    <span className="mt-0.5 line-clamp-2 text-sm">{message.body}</span>
                                </span>
                            </>
                        );

                        return (
                            <li key={message.id}>
                                {href ? (
                                    <Link to={href} className="hover:bg-muted/50 flex gap-3 px-4 py-3">
                                        {inner}
                                    </Link>
                                ) : (
                                    <div className="flex gap-3 px-4 py-3">{inner}</div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
