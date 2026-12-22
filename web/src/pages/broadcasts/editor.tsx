import { ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import RecipientPicker, { emptyPicks, pickCount } from '@/pages/broadcasts/recipient-picker';
import type { Audience, BroadcastDetail, BroadcastMessage, BroadcastRecipientRow, Picks, RecipientList } from '@/pages/broadcasts/types';
import { caseLabel } from '@/pages/cases/types';
import Composer, { type ComposerHandle } from '@/pages/inbox/composer';
import { useMutation } from '@tanstack/react-query';
import { Plus, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useBeforeUnload, useBlocker, useSearchParams, type BlockerFunction } from 'react-router-dom';

/**
 * Writing an udsendelse: the message, and who gets it. Used for a new one,
 * which is saved nowhere until somebody saves or sends it, and for a draft.
 * What saving, sending and changing the list mean is the parent's.
 *
 * Leaving the page with something unsaved asks first, and offers to keep it
 * as a draft. Closing the tab can only get the browser's own warning.
 */
export default function BroadcastEditor({
    list,
    listPending = false,
    listError,
    draft,
    unsavedList = false,
    save,
    send,
    addRecipients,
    removeRecipient,
    pickFrom,
    discard,
    onDiscarded,
}: {
    list: RecipientList;
    /** The list on screen is not the one picked yet. */
    listPending?: boolean;
    listError?: string;
    /** The saved draft being edited; none for a new one. */
    draft?: BroadcastDetail;
    /** The list itself would be lost by leaving. */
    unsavedList?: boolean;
    /** Both may answer with where to go next; saving on the way out ignores it. */
    save: (message: BroadcastMessage) => Promise<(() => void) | void>;
    send: (message: BroadcastMessage) => Promise<(() => void) | void>;
    addRecipients: (picks: Picks) => Promise<void>;
    removeRecipient: (row: BroadcastRecipientRow) => Promise<void>;
    /** Open the panel for adding recipients from the start, on this list. */
    pickFrom?: Audience;
    discard?: () => Promise<unknown>;
    onDiscarded?: () => void;
}) {
    const { t } = useTranslation('broadcasts');
    const composer = useRef<ComposerHandle>(null);
    const [subject, setSubject] = useState(draft?.subject ?? '');
    const [bodyHtml, setBodyHtml] = useState(draft?.bodyHtml ?? '');
    const [saved, setSaved] = useState<BroadcastMessage>({ subject, body_html: bodyHtml });
    const [errors, setErrors] = useState<Record<string, string | undefined>>({});
    const [confirmingSend, setConfirmingSend] = useState(false);
    const [confirmingDelete, setConfirmingDelete] = useState(false);

    // The composer writes the same message its own way (`<p></p>` for
    // nothing, say); compare with that, or an untouched one looks changed.
    useEffect(() => {
        const html = composer.current?.getHTML();
        if (!html) return;
        setBodyHtml(html);
        setSaved((current) => ({ ...current, body_html: html }));
    }, []);

    const message: BroadcastMessage = { subject, body_html: bodyHtml };
    const dirty = unsavedList || subject !== saved.subject || bodyHtml !== saved.body_html;

    const sendable = list.recipients.filter((row) => row.status === 'pending').length;
    const skipped = list.recipients.filter((row) => row.status === 'skipped').length;

    // Set while this page itself moves on after saving, sending or
    // discarding. The router asks the blocker during the `navigate` call.
    const finished = useRef(false);
    const blocker = useBlocker(
        useCallback<BlockerFunction>(
            ({ currentLocation, nextLocation }) => dirty && !finished.current && currentLocation.pathname !== nextLocation.pathname,
            [dirty],
        ),
    );
    useBeforeUnload(
        useCallback(
            (event) => {
                if (dirty) event.preventDefault();
            },
            [dirty],
        ),
    );
    function moveOn(navigate: (() => void) | void) {
        finished.current = true;
        navigate?.();
        finished.current = false;
    }

    function showError(err: unknown) {
        if (!(err instanceof ApiError)) throw err;
        setErrors({
            subject: err.fieldError('subject'),
            body_html: err.fieldError('body_html'),
            other:
                err.fieldError('recipients') ??
                err.fieldError('broadcast') ??
                err.fieldError('ids') ??
                (err.fieldError('subject') || err.fieldError('body_html') ? undefined : err.message),
        });
    }

    const saveDraft = useMutation({
        mutationFn: save,
        onMutate: () => setErrors({}),
        onSuccess: (navigate, written) => {
            setSaved(written);
            moveOn(navigate);
        },
        onError: showError,
    });

    const saveAndLeave = useMutation({
        mutationFn: save,
        onMutate: () => setErrors({}),
        onSuccess: () => blocker.proceed?.(),
        // Stay, with the reason on screen: leaving now would lose it.
        onError: (err) => {
            blocker.reset?.();
            showError(err);
        },
    });

    const sendNow = useMutation({
        mutationFn: send,
        onMutate: () => setErrors({}),
        onSuccess: (navigate) => {
            setConfirmingSend(false);
            moveOn(navigate);
        },
        onError: (err) => {
            setConfirmingSend(false);
            showError(err);
        },
    });

    const removeRow = useMutation({ mutationFn: removeRecipient, onError: showError });

    const discardDraft = useMutation({
        mutationFn: async () => discard?.(),
        onSuccess: () => moveOn(onDiscarded),
    });

    const busy = saveDraft.isPending || sendNow.isPending;

    return (
        <>
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold">{t('draft_heading')}</h1>
                        {draft && <Badge variant="secondary">{t('draft')}</Badge>}
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {list.recipients.length > 0 && t(`audience_${list.audience}`)}
                        {draft?.tagName ? ` · ${draft.tagName}` : ''}
                    </p>
                </div>
                <div className="flex gap-2">
                    {discard && (
                        <Button variant="ghost" className="text-neutral-400 hover:text-red-600" onClick={() => setConfirmingDelete(true)}>
                            {t('discard')}
                        </Button>
                    )}
                    <Button variant="outline" disabled={busy || (!draft && !dirty)} onClick={() => saveDraft.mutate(message)}>
                        {t('save_draft')}
                    </Button>
                    <Button disabled={sendable === 0 || busy || listPending} onClick={() => setConfirmingSend(true)}>
                        {t('send_to', { count: sendable })}
                    </Button>
                </div>
            </div>

            <InputError message={errors.other ?? listError} />

            <div className="grid gap-6 xl:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label>{t('field_message')}</Label>
                    <div className="flex flex-wrap gap-1" aria-label={t('placeholders')}>
                        {list.placeholders.map((name) => (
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
                    {list.withoutCase > 0 && list.placeholders.includes('sag') && (
                        <p className="text-muted-foreground text-xs">
                            {t('fallback_help', { count: list.withoutCase, example: '{sag|jeres opgave}' })}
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
                        <AddRecipients recipients={list.recipients} onAdd={addRecipients} pickFrom={pickFrom} />
                    </div>
                    {list.doubled.customers > 0 && (
                        <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                            {t('doubled_warning', { count: list.doubled.customers, max: list.doubled.max })}
                        </p>
                    )}
                    {skipped > 0 && <p className="text-muted-foreground text-sm">{t('skipped_note', { count: skipped })}</p>}
                    {list.recipients.length === 0 ? (
                        !listPending && <p className="text-muted-foreground text-sm">{t('no_recipients')}</p>
                    ) : (
                        <ul className="divide-y rounded-xl border">
                            {list.recipients.map((row) => (
                                <li
                                    key={row.caseFile ? `s${row.caseFile.id}` : `c${row.customer.id}`}
                                    className="flex items-center gap-3 px-3 py-2 text-sm"
                                >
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
                onConfirm={() => sendNow.mutate(message)}
                processing={sendNow.isPending}
            />
            <ConfirmDialog
                open={confirmingDelete}
                onOpenChange={setConfirmingDelete}
                title={t('discard_title')}
                confirmLabel={t('discard')}
                onConfirm={() => discardDraft.mutate()}
                processing={discardDraft.isPending}
            />
            <Dialog
                open={blocker.state === 'blocked'}
                onOpenChange={(open) => {
                    if (!open && !saveAndLeave.isPending) blocker.reset?.();
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('leave_title')}</DialogTitle>
                    </DialogHeader>
                    <DialogDescription>{t('leave_description')}</DialogDescription>
                    <DialogFooter className="gap-2">
                        <Button variant="ghost" disabled={saveAndLeave.isPending} onClick={() => blocker.reset?.()}>
                            {t('leave_stay')}
                        </Button>
                        <Button variant="outline" disabled={saveAndLeave.isPending} onClick={() => blocker.proceed?.()}>
                            {t('leave_without_saving')}
                        </Button>
                        <Button disabled={saveAndLeave.isPending} onClick={() => saveAndLeave.mutate(message)}>
                            {t('save_draft')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * People to write to, picked in a panel; whoever is already on the list
 * shows ticked and fixed.
 */
function AddRecipients({
    recipients,
    onAdd,
    pickFrom,
}: {
    recipients: BroadcastRecipientRow[];
    onAdd: (picks: Picks) => Promise<void>;
    pickFrom?: Audience;
}) {
    const { t } = useTranslation('broadcasts');
    const [open, setOpen] = useState(pickFrom !== undefined);
    const [, setParams] = useSearchParams();
    const [tab, setTab] = useState<Audience>(pickFrom ?? 'customers');
    const [picks, setPicks] = useState<Picks>(emptyPicks);
    const [error, setError] = useState<string>();
    const count = pickCount(picks);

    const onList: Picks = {
        customers: new Set(recipients.filter((row) => row.caseFile === null).map((row) => row.customer.id)),
        caseFiles: new Set(recipients.flatMap((row) => (row.caseFile ? [row.caseFile.id] : []))),
    };

    // The tag filter lives in the URL; like the search, it is gone the next
    // time the panel opens.
    function close() {
        setOpen(false);
        setParams(
            (current) => {
                const query = new URLSearchParams(current);
                query.delete('tag');
                return query;
            },
            { replace: true },
        );
    }

    const add = useMutation({
        mutationFn: () => onAdd(picks),
        onSuccess: () => {
            setPicks(emptyPicks());
            close();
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
            <Sheet open={open} onOpenChange={(next) => (next ? setOpen(true) : close())}>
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

export function RecipientCells({ row }: { row: BroadcastRecipientRow }) {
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
