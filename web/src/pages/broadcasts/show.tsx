import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import RecipientPicker, { emptyPicks, pickCount, picksBody } from '@/pages/broadcasts/recipient-picker';
import type { Audience, BroadcastDetail, BroadcastRecipientRow, Picks } from '@/pages/broadcasts/types';
import { caseLabel } from '@/pages/cases/types';
import Composer, { type ComposerHandle } from '@/pages/inbox/composer';
import { formatTimestamp } from '@/pages/inbox/shared';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, X } from 'lucide-react';
import { useRef, useState } from 'react';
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

function Draft({ broadcast, onChange, onGone }: { broadcast: BroadcastDetail; onChange: (next: BroadcastDetail) => void; onGone: () => void }) {
    const { t } = useTranslation('broadcasts');
    const queryClient = useQueryClient();
    const composer = useRef<ComposerHandle>(null);
    const [subject, setSubject] = useState(broadcast.subject);
    const [bodyHtml, setBodyHtml] = useState(broadcast.bodyHtml ?? '');
    const [errors, setErrors] = useState<Record<string, string | undefined>>({});
    const [confirmingSend, setConfirmingSend] = useState(false);
    const [confirmingDelete, setConfirmingDelete] = useState(false);

    const sendable = broadcast.recipients.filter((row) => row.status === 'pending').length;
    const skipped = broadcast.recipients.filter((row) => row.status === 'skipped').length;

    const save = () => api.patch<{ broadcast: BroadcastDetail }>(`/api/broadcasts/${broadcast.id}`, { subject, body_html: bodyHtml });

    const saveDraft = useMutation({ mutationFn: save, onSuccess: ({ broadcast: next }) => onChange(next) });

    const send = useMutation({
        // What is on screen is what goes out: saved first, then sent.
        mutationFn: async () => {
            await save();
            return api.post<{ broadcast: BroadcastDetail }>(`/api/broadcasts/${broadcast.id}/send`);
        },
        onSuccess: ({ broadcast: next }) => {
            setConfirmingSend(false);
            onChange(next);
            queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
        },
        onError: (err) => {
            setConfirmingSend(false);
            if (err instanceof ApiError) {
                setErrors({
                    subject: err.fieldError('subject'),
                    body_html: err.fieldError('body_html'),
                    other:
                        err.fieldError('recipients') ??
                        err.fieldError('broadcast') ??
                        (err.fieldError('subject') || err.fieldError('body_html') ? undefined : err.message),
                });
            } else throw err;
        },
    });

    const removeRow = useMutation({
        mutationFn: (row: BroadcastRecipientRow) =>
            api.delete<{ broadcast: BroadcastDetail }>(`/api/broadcasts/${broadcast.id}/recipients/${row.id}`),
        onSuccess: ({ broadcast: next }) => onChange({ ...next, subject, bodyHtml }),
    });

    const discard = useMutation({ mutationFn: () => api.delete(`/api/broadcasts/${broadcast.id}`), onSuccess: onGone });

    return (
        <>
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold">{t('draft_heading')}</h1>
                        <Badge variant="secondary">{t('draft')}</Badge>
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t(`audience_${broadcast.audience}`)}
                        {broadcast.tagName ? ` · ${broadcast.tagName}` : ''}
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button variant="ghost" className="text-neutral-400 hover:text-red-600" onClick={() => setConfirmingDelete(true)}>
                        {t('discard')}
                    </Button>
                    <Button variant="outline" disabled={saveDraft.isPending} onClick={() => saveDraft.mutate()}>
                        {t('save_draft')}
                    </Button>
                    <Button disabled={sendable === 0 || send.isPending} onClick={() => setConfirmingSend(true)}>
                        {t('send_to', { count: sendable })}
                    </Button>
                </div>
            </div>

            <InputError message={errors.other} />

            <div className="grid gap-6 xl:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label>{t('field_message')}</Label>
                    <div className="flex flex-wrap gap-1" aria-label={t('placeholders')}>
                        {broadcast.placeholders.map((name) => (
                            <button
                                key={name}
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => composer.current?.insertText(`{${name}}`)}
                                className="bg-muted hover:bg-muted/70 rounded-full px-2 py-0.5 font-mono text-xs"
                            >
                                {`{${name}}`}
                            </button>
                        ))}
                    </div>
                    <div className="rounded-md border">
                        <Composer
                            ref={composer}
                            placeholder={t('field_message_placeholder')}
                            ariaLabel={t('field_message')}
                            canFormat
                            content={bodyHtml}
                            onEmptyChange={() => {}}
                            onChange={setBodyHtml}
                            subject={{ value: subject, placeholder: t('field_subject_placeholder'), label: t('field_subject'), onChange: setSubject }}
                        />
                    </div>
                    {/* Only a mix needs it: with no sag on the list, no sag
                        placeholder is offered. */}
                    {broadcast.withoutCase > 0 && broadcast.placeholders.includes('sag') && (
                        <p className="text-muted-foreground text-xs">
                            {t('fallback_help', { count: broadcast.withoutCase, example: '{sag|jeres opgave}' })}
                        </p>
                    )}
                    <p className="text-muted-foreground text-xs">{t('field_message_help')}</p>
                    <InputError message={errors.subject ?? errors.body_html} />
                </div>

                <section aria-labelledby="recipients-heading" className="space-y-2">
                    <div className="flex items-center justify-between gap-2">
                        <h2 id="recipients-heading" className="text-sm font-semibold">
                            {t('recipients_heading', { count: sendable })}
                        </h2>
                        <AddRecipients broadcast={broadcast} onAdded={(next) => onChange({ ...next, subject, bodyHtml })} />
                    </div>
                    {broadcast.doubled.customers > 0 && (
                        <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                            {t('doubled_warning', { count: broadcast.doubled.customers, max: broadcast.doubled.max })}
                        </p>
                    )}
                    {skipped > 0 && <p className="text-muted-foreground text-sm">{t('skipped_note', { count: skipped })}</p>}
                    {broadcast.recipients.length === 0 ? (
                        <p className="text-muted-foreground text-sm">{t('no_recipients')}</p>
                    ) : (
                        <ul className="divide-y rounded-xl border">
                            {broadcast.recipients.map((row) => (
                                <li key={row.id} className="flex items-center gap-3 px-3 py-2 text-sm">
                                    <RecipientCells row={row} />
                                    {row.status === 'skipped' && <Badge variant="secondary">{t('status_skipped')}</Badge>}
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="h-7 w-7 shrink-0"
                                        aria-label={t('remove_recipient', { name: row.customer.name ?? '' })}
                                        disabled={removeRow.isPending}
                                        onClick={() => removeRow.mutate(row)}
                                    >
                                        <X className="h-4 w-4" />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <ConfirmDialog
                open={confirmingSend}
                onOpenChange={setConfirmingSend}
                title={t('confirm_send_title', { count: sendable })}
                description={t('confirm_send_description')}
                confirmLabel={t('send')}
                onConfirm={() => send.mutate()}
                processing={send.isPending}
            />
            <ConfirmDialog
                open={confirmingDelete}
                onOpenChange={setConfirmingDelete}
                title={t('discard_title')}
                confirmLabel={t('discard')}
                onConfirm={() => discard.mutate()}
                processing={discard.isPending}
            />
        </>
    );
}

/**
 * More people on a draft, from the same picker the draft was made with;
 * whoever is already on it shows ticked and fixed.
 */
function AddRecipients({ broadcast, onAdded }: { broadcast: BroadcastDetail; onAdded: (next: BroadcastDetail) => void }) {
    const { t } = useTranslation('broadcasts');
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState<Audience>('customers');
    const [picks, setPicks] = useState<Picks>(emptyPicks);
    const [error, setError] = useState<string>();
    const count = pickCount(picks);

    const onList: Picks = {
        customers: new Set(broadcast.recipients.filter((row) => row.caseFile === null).map((row) => row.customer.id)),
        caseFiles: new Set(broadcast.recipients.flatMap((row) => (row.caseFile ? [row.caseFile.id] : []))),
    };

    const add = useMutation({
        mutationFn: () => api.post<{ broadcast: BroadcastDetail }>(`/api/broadcasts/${broadcast.id}/recipients`, picksBody(picks)),
        onSuccess: ({ broadcast: next }) => {
            onAdded(next);
            setPicks(emptyPicks());
            setOpen(false);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('ids') ?? err.message);
            else throw err;
        },
    });

    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Plus className="h-4 w-4" />
                {t('add_recipients')}
            </Button>
            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:max-w-xl">
                    <SheetHeader className="border-b px-6 py-4 text-left">
                        <SheetTitle className="text-base">{t('add_recipients')}</SheetTitle>
                        <SheetDescription className="sr-only">{t('add_recipients_description')}</SheetDescription>
                    </SheetHeader>
                    <div className="min-h-0 flex-1 overflow-y-auto px-6 py-4">
                        <RecipientPicker tab={tab} onTabChange={setTab} picks={picks} onPicksChange={setPicks} onList={onList} />
                    </div>
                    <div className="space-y-2 border-t px-6 py-3">
                        <InputError message={error} />
                        <Button
                            disabled={count === 0 || add.isPending}
                            onClick={() => {
                                setError(undefined);
                                add.mutate();
                            }}
                        >
                            {t('add_count', { count })}
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </>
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

function RecipientCells({ row }: { row: BroadcastRecipientRow }) {
    return (
        <span className="min-w-0 flex-1">
            <span className="block truncate">
                {row.customer.name}
                {row.caseFile && <span className="text-muted-foreground"> · {caseLabel(row.caseFile)}</span>}
            </span>
            {row.address && <span className="text-muted-foreground block truncate text-xs">{row.address}</span>}
        </span>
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
