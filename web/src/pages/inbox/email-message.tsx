import { api } from '@/api/client';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import AttachmentView from '@/pages/inbox/attachment';
import { CaseFileChip } from '@/pages/inbox/case-file-chip';
import { formatExact, formatTimestamp, type CaseRef, type MessageItem, type OriginalEmail } from '@/pages/inbox/shared';
import { useQuery } from '@tanstack/react-query';
import { CalendarCheck, ChevronRight, Megaphone } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * "Anna Larsen <anna@kunde.dk>" as its two parts. A bare address is its own
 * name; nothing at all leaves both empty for the caller to fill.
 */
export function parseMailbox(value: string | null): { name: string | null; address: string | null } {
    if (!value) return { name: null, address: null };

    const match = value.match(/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/);
    if (match) {
        const name = match[1].trim();
        return { name: name === '' ? null : name, address: match[2].trim() };
    }

    return { name: null, address: value.trim() };
}

/**
 * An email in the timeline: a short letter rather than a chat bubble — who
 * wrote it and when across the top, the subject where an exchange starts,
 * then only the new words. The quoted chain and the firm's footer stay out
 * of the way behind "Vis hele mailen", which opens the mail as it was.
 *
 * Inbound sits on the card surface with a hairline; the firm's own on a
 * muted fill with no line, so the two sides read apart at a glance
 * without either shouting.
 */
export function EmailMessage({
    message,
    conversationId,
    customerName,
    subject,
    openCaseFiles,
    onMediaLoad,
}: {
    message: MessageItem;
    conversationId: number;
    customerName: string | null;
    subject: string | null;
    openCaseFiles: CaseRef[];
    onMediaLoad: () => void;
}) {
    const { t } = useTranslation('inbox');
    const [open, setOpen] = useState(false);
    const outbound = message.direction === 'outbound';
    const mailbox = parseMailbox(message.email?.from ?? null);

    // Who, in the words a person would use: the firm's writer on the way
    // out, the sender's own name (or the customer's, or the bare address)
    // on the way in.
    const name = outbound ? (message.author?.name ?? mailbox.address) : (mailbox.name ?? customerName ?? mailbox.address);
    const address = outbound || mailbox.name === null ? null : mailbox.address;

    const images = message.attachments.filter((attachment) => attachment.contentType.startsWith('image/'));
    const files = message.attachments.filter((attachment) => !attachment.contentType.startsWith('image/'));
    const hasMore = message.email?.hasMore ?? false;

    return (
        <li className={cn('group flex', outbound && 'justify-end')}>
            <article
                className={cn('w-full max-w-[min(38rem,88%)] overflow-hidden rounded-xl text-sm', outbound ? 'bg-muted' : 'bg-card border')}
                aria-label={t('email_from', { name: name ?? '' })}
            >
                <header className="flex items-baseline gap-2 px-4 pt-3">
                    <span className="truncate font-medium">{name}</span>
                    {address && <span className="text-muted-foreground truncate text-xs">{address}</span>}
                    <time
                        className="text-muted-foreground ml-auto shrink-0 text-xs tabular-nums"
                        dateTime={message.sentAt}
                        title={formatExact(message.sentAt)}
                    >
                        {formatTimestamp(message.sentAt)}
                    </time>
                </header>

                <CaseFileChip message={message} conversationId={conversationId} openCaseFiles={openCaseFiles} className="px-4 pt-1" />

                {/* An invitation is otherwise just an email: the chip says
                    which one it was, so nobody has to recognise the text. */}
                {message.invitation && (
                    <p className="text-muted-foreground flex items-center gap-1 px-4 pt-1 text-xs font-medium">
                        <CalendarCheck className="h-3.5 w-3.5 shrink-0" aria-hidden />
                        <Link to={`/invitations/${message.invitation.id}`} className="truncate underline-offset-2 hover:underline">
                            {t('invitation_chip', { title: message.invitation.title })}
                        </Link>
                    </p>
                )}
                {message.broadcast && (
                    <p className="text-muted-foreground flex items-center gap-1 px-4 pt-1 text-xs font-medium">
                        <Megaphone className="h-3.5 w-3.5 shrink-0" aria-hidden />
                        <Link to={`/inbox/broadcasts/${message.broadcast.id}`} className="truncate underline-offset-2 hover:underline">
                            {t('broadcast_chip', { subject: message.broadcast.subject })}
                        </Link>
                    </p>
                )}

                {/* Said once, on the message that started the exchange — not
                    repeated down the thread, where it would just be noise. */}
                {subject && <h3 className="px-4 pt-1 font-semibold text-balance">{subject}</h3>}

                <div className="px-4 pt-2 pb-3">
                    {(images.length > 0 || files.length > 0) && (
                        <div className="mb-2 space-y-1">
                            {images.length > 0 && (
                                <div className={cn(images.length > 1 && 'grid grid-cols-2 gap-1')}>
                                    {images.map((attachment) => (
                                        <AttachmentView key={attachment.id} attachment={attachment} onMediaLoad={onMediaLoad} />
                                    ))}
                                </div>
                            )}
                            {files.map((attachment) => (
                                <AttachmentView key={attachment.id} attachment={attachment} onMediaLoad={onMediaLoad} />
                            ))}
                        </div>
                    )}
                    {/* Sanitized server-side before it was stored. */}
                    {message.bodyHtml ? (
                        <div className="rich-body leading-relaxed break-words" dangerouslySetInnerHTML={{ __html: message.bodyHtml }} />
                    ) : (
                        message.body !== '' && <p className="leading-relaxed break-words whitespace-pre-wrap">{message.body}</p>
                    )}
                </div>

                {(hasMore || message.automatic) && (
                    <footer
                        className={cn(
                            'text-muted-foreground flex items-center gap-2 border-t px-4 py-2 text-xs',
                            outbound && 'border-foreground/[0.06]',
                        )}
                    >
                        {/* An out-of-office stays in the timeline but moved
                            nothing — said here, so nobody wonders why it is
                            not in Afventer. */}
                        {message.automatic && <span>{t('automatic_reply')}</span>}
                        {message.email?.hasFooter && <span>{t('footer_hidden')}</span>}
                        {hasMore && (
                            <button
                                type="button"
                                onClick={() => setOpen(true)}
                                className="hover:text-foreground focus-visible:ring-ring -my-1 ml-auto inline-flex items-center gap-0.5 rounded-sm py-1 font-medium transition-colors focus-visible:ring-2 focus-visible:outline-hidden"
                            >
                                {t('show_full_email')}
                                <ChevronRight className="h-3.5 w-3.5" aria-hidden />
                            </button>
                        )}
                    </footer>
                )}
            </article>

            {hasMore && <OriginalEmailSheet conversationId={conversationId} messageId={message.id} open={open} onOpenChange={setOpen} />}
        </li>
    );
}

/**
 * The mail as it was sent or received — envelope, quoted chain, footer and
 * all — fetched only when somebody opens it.
 */
function OriginalEmailSheet({
    conversationId,
    messageId,
    open,
    onOpenChange,
}: {
    conversationId: number;
    messageId: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation('inbox');

    const { data, isPending, isError } = useQuery({
        queryKey: ['conversations', conversationId, 'messages', messageId, 'original'],
        queryFn: () => api.get<{ original: OriginalEmail }>(`/api/conversations/${conversationId}/messages/${messageId}/original`),
        enabled: open,
        staleTime: Infinity,
    });

    const original = data?.original;

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:max-w-2xl">
                <SheetHeader className="border-b px-6 py-4 text-left">
                    <SheetTitle className="pr-8 text-base text-balance">{original?.subject ?? t('full_email_title')}</SheetTitle>
                    <SheetDescription className="sr-only">{t('full_email_description')}</SheetDescription>
                </SheetHeader>

                <div className="min-h-0 flex-1 overflow-y-auto">
                    {isPending && open ? (
                        <div className="space-y-3 px-6 py-5">
                            <Skeleton className="h-4 w-2/3" />
                            <Skeleton className="h-4 w-1/2" />
                            <Skeleton className="mt-6 h-24 w-full" />
                        </div>
                    ) : isError || !original ? (
                        <p className="text-muted-foreground px-6 py-5 text-sm">{t('full_email_error')}</p>
                    ) : (
                        <>
                            <dl className="grid grid-cols-[4rem_minmax(0,1fr)] gap-x-3 gap-y-1.5 border-b px-6 py-4 text-sm">
                                <Envelope label={t('full_email_from')}>
                                    {original.direction === 'outbound' && original.author
                                        ? `${original.author} · ${original.from ?? ''}`
                                        : original.from}
                                </Envelope>
                                <Envelope label={t('full_email_to')}>{original.to}</Envelope>
                                {original.cc && <Envelope label={t('full_email_cc')}>{original.cc}</Envelope>}
                                <Envelope label={t('full_email_date')}>{formatExact(original.sentAt)}</Envelope>
                            </dl>
                            <div className="px-6 py-5 text-sm">
                                {original.html ? (
                                    <div
                                        className="rich-body full-email leading-relaxed break-words"
                                        dangerouslySetInnerHTML={{ __html: original.html }}
                                    />
                                ) : (
                                    <p className="leading-relaxed break-words whitespace-pre-wrap">{original.text}</p>
                                )}
                            </div>
                        </>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function Envelope({ label, children }: { label: string; children: ReactNode }) {
    return (
        <>
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="break-words">{children || '—'}</dd>
        </>
    );
}
